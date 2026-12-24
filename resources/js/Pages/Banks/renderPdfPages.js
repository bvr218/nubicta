import { getDocument, PDFWorker } from 'pdfjs-dist';
import PdfJsWorker from 'pdfjs-dist/build/pdf.worker.min.mjs?worker&inline';

const MAX_SOURCE_SIZE = 10 * 1024 * 1024;
const MAX_PAGES = 12;
const MAX_TOTAL_IMAGE_SIZE = 15 * 1024 * 1024;
const MAX_PAGE_DIMENSION = 1900;
const JPEG_QUALITY = 0.88;

const canvasToJpeg = (canvas) => new Promise((resolve, reject) => {
    canvas.toBlob((blob) => {
        if (blob) return resolve(blob);
        reject(new Error('El navegador no pudo preparar la imagen de una página del PDF.'));
    }, 'image/jpeg', JPEG_QUALITY);
});

export async function renderPdfPages(file) {
    if (file.size > MAX_SOURCE_SIZE) {
        throw new Error('El PDF supera el límite de 10 MB.');
    }

    let loadingTask;
    try {
        const worker = new PDFWorker({ port: new PdfJsWorker() });
        loadingTask = getDocument({ data: new Uint8Array(await file.arrayBuffer()), worker });
        const pdf = await loadingTask.promise;
        if (pdf.numPages > MAX_PAGES) {
            throw new Error(`El PDF tiene ${pdf.numPages} páginas; el máximo permitido es ${MAX_PAGES}.`);
        }

        const images = [];
        let totalSize = 0;
        for (let pageNumber = 1; pageNumber <= pdf.numPages; pageNumber++) {
            const page = await pdf.getPage(pageNumber);
            const initialViewport = page.getViewport({ scale: 1 });
            const scale = Math.min(2, MAX_PAGE_DIMENSION / Math.max(initialViewport.width, initialViewport.height));
            const viewport = page.getViewport({ scale });
            const canvas = document.createElement('canvas');
            canvas.width = Math.ceil(viewport.width);
            canvas.height = Math.ceil(viewport.height);
            const context = canvas.getContext('2d', { alpha: false });
            if (!context) throw new Error('El navegador no pudo crear el lienzo para renderizar el PDF.');

            try {
                await page.render({ canvas, canvasContext: context, viewport }).promise;
                const blob = await canvasToJpeg(canvas);
                if (blob.type !== 'image/jpeg') {
                    throw new Error('El navegador no pudo exportar las páginas del PDF como JPEG.');
                }
                totalSize += blob.size;
                if (totalSize > MAX_TOTAL_IMAGE_SIZE) {
                    throw new Error('Las páginas renderizadas superan el límite combinado de 15 MB.');
                }
                images.push(new File([blob], `pagina-${pageNumber}.jpg`, { type: 'image/jpeg' }));
            } finally {
                canvas.width = 0;
                canvas.height = 0;
                page.cleanup();
            }
        }

        return images;
    } catch (error) {
        if (error instanceof Error && error.message) {
            throw new Error(`No fue posible preparar el PDF: ${error.message}`, { cause: error });
        }
        throw new Error('No fue posible leer o renderizar el PDF.');
    } finally {
        if (loadingTask) await loadingTask.destroy();
    }
}
