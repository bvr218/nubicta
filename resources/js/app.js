import { createApp, h } from 'vue';
import { createInertiaApp, http, router } from '@inertiajs/vue3';
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome';
import './icons';
import AppLayout from './Layouts/AppLayout.vue';
import AppDialog from './Components/AppDialog.vue';
import { alertDialog } from './composables/dialog';

for (const key of Object.keys(localStorage)) {
    if (key.startsWith('friigo.')) {
        localStorage.setItem(`nubicta.${key.slice(7)}`, localStorage.getItem(key));
        localStorage.removeItem(key);
    }
}

/*
 * Pestaña vieja: cada petición lleva en X-Empresa la empresa con la que se pintó la página. Si en otra pestaña se cambió
 * de empresa, el servidor rechaza los guardados con 409 y aquí se avisa que hay que recargar.
 */
const STALE_COMPANY = 'Cambiaste de empresa en otra pestaña. Recarga la página antes de guardar.';
let pageCompanyId = null;
const companyOf = (page) => page?.props?.auth?.company?.id ?? null;
// Solo a este mismo sitio: la empresa activa no se le cuenta a otros servidores.
const sameOrigin = (url) => {
    try {
        return new URL(String(url ?? ''), window.location.href).origin === window.location.origin;
    } catch {
        return false;
    }
};
const withCompany = (headers) => (pageCompanyId ? { ...headers, 'X-Empresa': String(pageCompanyId) } : headers);

http.onRequest((config) => (sameOrigin(config.url) ? { ...config, headers: withCompany(config.headers ?? {}) } : config));
router.on('navigate', (event) => { pageCompanyId = companyOf(event.detail.page); });
router.on('httpException', (event) => {
    const { status, data } = event.detail.response;
    if (status !== 409) return;
    event.preventDefault();
    let message = typeof data === 'object' ? data?.message : null;
    if (!message && typeof data === 'string') {
        try { message = JSON.parse(data).message; } catch { /* respuesta sin JSON */ }
    }
    alertDialog(message || STALE_COMPANY);
});

// Las pantallas que llaman fetch() a rutas propias también envían la empresa.
const nativeFetch = window.fetch.bind(window);
window.fetch = (input, init = {}) => {
    if (!pageCompanyId || !sameOrigin(input instanceof Request ? input.url : input)) return nativeFetch(input, init);
    const headers = new Headers(init.headers ?? (input instanceof Request ? input.headers : undefined));
    headers.set('X-Empresa', String(pageCompanyId));
    return nativeFetch(input, { ...init, headers });
};

createInertiaApp({
    title: (title) => {
        const appName = import.meta.env.VITE_APP_NAME || 'Laravel';
        return title ? `${title} - ${appName}` : appName;
    },
    resolve: (name) => {
        const pages = import.meta.glob('./Pages/**/*.vue', { eager: true });
        const page = pages[`./Pages/${name}.vue`];
        if (!page) {
            throw new Error(`Página no encontrada: ${name}`);
        }
        if (page.default.layout === undefined && !name.startsWith('Auth/')) {
            page.default.layout = AppLayout;
        }
        return page;
    },
    setup({ el, App, props, plugin }) {
        pageCompanyId = companyOf(props.initialPage);
        createApp({ render: () => [h(App, props), h(AppDialog)] })
            .use(plugin)
            .component('Icon', FontAwesomeIcon)
            .mount(el);
    },
    progress: { color: '#0275b3' },
});
