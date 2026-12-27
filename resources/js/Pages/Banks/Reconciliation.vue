<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { confirmDialog } from '../../composables/dialog';
import PageHeader from '../../Components/PageHeader.vue';
import AccountPicker from '../../Components/AccountPicker.vue';

/* Conciliacion bancaria con extracto Bancolombia: importar, cruzar automatico/manual y contabilizar partidas del banco. */
const props = defineProps({
    tabs: Array, banks: Array, bank: Number, bankInstructions: Object, until: String, summary: Object, matched: Array, statements: Array, concepts: Array,
});
const page = usePage();
const errors = computed(() => page.props.errors ?? {});
const money = (v) => (v === null || v === undefined ? '—' : Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
const filters = reactive({ cuenta: props.bank, corte: props.until });
const upload = useForm({ bank_account_id: props.bank, file: null, file_name: '', source_size: null, pages: [], year: Number((props.until ?? '').slice(0, 4)) || new Date().getFullYear(), additional_instructions: '' });
const pdfInstructionsOpen = ref(false);
const additionalInstructions = ref('');
const renderingPdf = ref(false);
const pdfRenderError = ref('');
const picked = reactive({ bank: [], book: [] });
const listSearch = reactive({ bank: '', book: '' });
const concept = reactive({});
const accountFor = reactive({});
const accountLabel = reactive({});
const busy = ref(false);
const s = computed(() => props.summary);

const searchText = (value) => String(value ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
const filterRows = (rows, query, fields) => {
    const term = searchText(query.trim());
    return term ? rows.filter((row) => fields.some((field) => {
        const value = row[field];
        return [value, field === 'amount' ? money(value) : null].some((candidate) => searchText(candidate).includes(term));
    })) : rows;
};
const bankOnly = computed(() => {
    const rows = s.value?.bank_only ?? [];
    const term = searchText(listSearch.bank.trim());
    if (!term) return rows;
    return rows.filter((row) => {
        const conceptText = [
            props.concepts.find((item) => item.key === concept[row.id])?.label,
            row.interbank ? `Interbancario - ${row.interbank.bank_name}` : null,
        ];
        const selectedAccount = ['other', 'interbank'].includes(concept[row.id]) ? accountLabel[row.id] : null;
        return [row.date, row.description, row.reference, row.branch, row.amount, money(row.amount), ...conceptText, selectedAccount, row.interbank?.bank_name]
            .some((value) => searchText(value).includes(term));
    });
});
const bookOnly = computed(() => filterRows(s.value?.book_only ?? [], listSearch.book, ['date', 'document', 'contact', 'amount']));
const selectedBank = computed(() => (s.value?.bank_only ?? []).filter((l) => picked.bank.includes(l.id)));
const selectedBook = computed(() => (s.value?.book_only ?? []).filter((l) => picked.book.includes(l.id)));
const matchDifference = computed(() => Math.round((selectedBank.value.reduce((total, l) => total + l.amount, 0) - selectedBook.value.reduce((total, l) => total + l.amount, 0)) * 100) / 100);
const canMatch = computed(() => (selectedBank.value.length > 0 || selectedBook.value.length > 0) && matchDifference.value === 0);
const sameAmount = (l) => selectedBank.value.some((bankLine) => Math.abs(bankLine.amount - l.amount) < 0.01);
const allVisibleSelected = (rows, selected) => rows.length > 0 && rows.every((row) => selected.includes(row.id));
const toggleVisible = (list, rows, checked) => {
    const visibleIds = rows.map((row) => row.id);
    picked[list] = checked
        ? [...new Set([...picked[list], ...visibleIds])]
        : picked[list].filter((id) => !visibleIds.includes(id));
};
const updatePostingConcept = (line, selectedConcept) => {
    if (selectedConcept === 'interbank' && line.interbank) {
        accountFor[line.id] = line.interbank.account_id;
        accountLabel[line.id] = line.interbank.account_label;
    } else if (selectedConcept === 'other') {
        accountFor[line.id] = null;
        accountLabel[line.id] = '';
    }
};
const TYPES = { auto: 'Automático', manual: 'Manual', created: 'Contabilizado', zero: 'Saldo cero' };

const consult = () => router.get('/bancos/conciliacion', { cuenta: filters.cuenta, corte: filters.corte }, { preserveState: false });
const opts = { preserveScroll: true, onStart: () => (busy.value = true), onFinish: () => (busy.value = false) };
const auto = () => router.post('/bancos/conciliacion/auto', { bank_account_id: props.bank }, opts);
const match = () => router.post('/bancos/conciliacion/cruzar', { bank_line_ids: picked.bank, ledger_line_ids: picked.book }, {
    ...opts,
    onSuccess: () => { picked.bank = []; picked.book = []; },
});
const unmatch = (line) => router.post('/bancos/conciliacion/descruzar', { line_id: line.id, match_group_id: line.match_group_id }, opts);
const post = (l) => router.post('/bancos/conciliacion/contabilizar', {
    line_id: l.id,
    concept: concept[l.id],
    account_id: accountFor[l.id] ?? null,
    counterpart_line_id: concept[l.id] === 'interbank' ? l.interbank?.id : null,
}, opts);
const removeStatement = async (st) => (await confirmDialog(`¿Eliminar la importación ${st.file_name}?`)) && router.delete(`/bancos/conciliacion/extracto/${st.id}`, { ...opts, onSuccess: consult });
const isPdfUpload = computed(() => /\.pdf$/i.test(upload.file?.name ?? upload.file_name ?? ''));
const fileError = computed(() => upload.errors.file || upload.errors.pages || Object.entries(upload.errors).find(([key]) => key.startsWith('pages.'))?.[1] || errors.value.file);
const diagnosticUrl = computed(() => upload.errors.ai_diagnostic || errors.value.ai_diagnostic);
watch(() => props.bank, (bank) => { upload.bank_account_id = bank; });
watch(() => filters.cuenta, consult);
watch(() => props.summary?.bank_only, (rows) => {
    for (const line of rows ?? []) {
        concept[line.id] = line.suggest;
        if (line.interbank) {
            accountFor[line.id] = line.interbank.account_id;
            accountLabel[line.id] = line.interbank.account_label;
        }
    }
}, { immediate: true });
const onFileChange = (event) => {
    upload.file = event.target.files?.[0] ?? null;
    upload.file_name = '';
    upload.source_size = null;
    upload.pages = [];
    pdfRenderError.value = '';
    upload.clearErrors('file', 'pages', 'pages.0', 'ai_diagnostic');
};
const sendUpload = async () => {
    if (upload.processing || renderingPdf.value) return;
    upload.bank_account_id = filters.cuenta;
    upload.additional_instructions = additionalInstructions.value;
    if (isPdfUpload.value && upload.pages.length === 0) {
        const sourceFile = upload.file;
        if (!sourceFile) {
            pdfRenderError.value = 'Selecciona nuevamente el archivo PDF para prepararlo.';
            return;
        }
        renderingPdf.value = true;
        pdfRenderError.value = '';
        try {
            const { renderPdfPages } = await import('./renderPdfPages');
            upload.pages = await renderPdfPages(sourceFile);
            upload.file_name = sourceFile.name;
            upload.source_size = sourceFile.size;
        } catch (error) {
            pdfRenderError.value = error instanceof Error ? error.message : 'No fue posible preparar el PDF.';
            return;
        } finally {
            renderingPdf.value = false;
        }
    }
    upload.post('/bancos/conciliacion/importar', {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            pdfInstructionsOpen.value = false;
            upload.reset('file', 'file_name', 'source_size', 'pages', 'additional_instructions');
            pdfRenderError.value = '';
            consult();
        },
    });
};
const submitUpload = () => {
    if (!isPdfUpload.value) return sendUpload();
    additionalInstructions.value = props.bankInstructions?.[filters.cuenta] ?? '';
    pdfInstructionsOpen.value = true;
};
</script>

<template>
    <Head title="Conciliación bancaria" />
    <PageHeader title="Cajas y bancos" :tabs="tabs" active="Conciliación bancaria" />
    <h2 class="-mx-3 md:-mx-[22px] border-b border-line bg-white px-[22px] py-[18px] text-[22px] font-semibold text-ink">Conciliación bancaria</h2>

    <section class="s-card mt-[18px] flex flex-wrap items-end gap-4 p-4 text-[12px]">
        <label class="flex flex-col gap-1">Cuenta bancaria
            <select v-model="filters.cuenta" class="s-input h-[32px] min-w-[300px]">
                <option v-for="b in banks" :key="b.id" :value="b.id">{{ b.account }} - {{ b.name }}</option>
            </select>
        </label>
        <label class="flex flex-col gap-1">Fecha de corte <input v-model="filters.corte" type="date" class="s-input h-[32px]" /></label>
        <button type="button" class="s-btn s-btn-primary" @click="consult">Consultar</button>
        <button type="button" class="s-btn s-btn-outline" :disabled="busy || !summary?.from" @click="auto"><Icon icon="link" /> Conciliar automáticamente</button>
    </section>

    <section class="s-card mt-[14px] p-4 text-[12px]">
        <h3 class="text-[13px] font-bold">Importar extracto</h3>
        <p class="mt-1 text-muted">Descarga los movimientos de tu banco en Excel, CSV o TXT. Se reconocen las columnas FECHA, DESCRIPCIÓN, SUCURSAL/CANAL, REFERENCIA, DCTO., VALOR (o DÉBITO y CRÉDITO) y SALDO, y también el archivo plano sin encabezado. Los PDF se renderizan en el navegador y sus páginas se analizan con IA; los movimientos ya importados no se duplican.</p>
        <form class="mt-3 flex flex-wrap items-end gap-3" @submit.prevent="submitUpload">
            <input type="file" accept=".xlsx,.xls,.csv,.txt,.ods,.prn,.pdf,application/pdf" class="text-[12px]" @change="onFileChange" />
            <label class="flex flex-col gap-1">Año (si el extracto trae fechas dd/mm) <input v-model="upload.year" type="number" class="s-input h-[32px] w-[110px]" /></label>
            <button type="submit" class="s-btn s-btn-primary" :disabled="upload.processing || renderingPdf || !upload.file"><Icon icon="file-import" /> Importar</button>
            <span v-if="fileError" class="text-[#c62828]">
                {{ fileError }}
                <a v-if="diagnosticUrl" :href="diagnosticUrl" class="ml-1 underline">ver más detalles</a>
            </span>
        </form>
    </section>

    <div v-if="errors.line" class="mt-[14px] rounded-[2px] border border-[#e57373] bg-[#fdecea] px-4 py-2 text-[12px] text-[#c62828]">{{ errors.line }}</div>

    <div v-if="pdfInstructionsOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 px-4" @click.self="!upload.processing && !renderingPdf && (pdfInstructionsOpen = false)">
        <section class="s-card w-full max-w-[560px] p-5" role="dialog" aria-modal="true" aria-labelledby="pdf-instructions-title">
            <h2 id="pdf-instructions-title" class="text-[18px] font-semibold text-ink">Instrucciones IA adicionales para este banco</h2>
            <p class="mt-2 text-[13px] text-muted">Si al importar los movimientos quedan diferencias, toma mal los saldos, signos etc, indicale a la IA como interpretar este extracto. <br>Estas instrucciones se guardarán para la cuenta seleccionada y se usarán en futuras importaciones con IA de PDF.</p>
            <label class="mt-4 flex flex-col gap-2 text-[13px] text-ink">
                Instrucciones para extraer movimientos
                <textarea v-model="additionalInstructions" rows="5" maxlength="5000" class="s-input h-auto w-full py-[8px]" :disabled="upload.processing || renderingPdf" placeholder="Ej.: Davivienda:&#10Este extracto puede contener datos de la cuenta corriente y cuenta de ahorros, extrae unicamente lo relacionado con la cuenta de ahorros.&#10&#10El valor del movimiento tiene el signo + o - al lado derecho&#10ej.&#10valor recibido $ 110,000.00-&#10valor a registrar -110000.00" />
            </label>
            <div v-if="renderingPdf || upload.processing" class="mt-4 flex items-center gap-3 rounded border border-line bg-slate-50 px-3 py-3 text-[13px] text-ink" role="status" aria-live="polite">
                <Icon icon="spinner" class="shrink-0 text-primary animate-spin" />
                <span>
                    {{ renderingPdf ? 'Preparando las páginas del PDF…' : 'Enviando las páginas a la IA y esperando la extracción. El tiempo depende de la cantidad de páginas.' }}
                </span>
            </div>
            <p v-if="pdfRenderError || fileError" class="mt-2 text-[12px] text-[#c62828]" role="alert">
                {{ pdfRenderError || fileError }}
                <a v-if="diagnosticUrl" :href="diagnosticUrl" class="ml-1 underline">ver más detalles</a>
            </p>
            <div class="mt-5 flex justify-end gap-3">
                <button type="button" class="s-btn s-btn-outline" :disabled="upload.processing || renderingPdf" @click="pdfInstructionsOpen = false">Cancelar</button>
                <button type="button" class="s-btn s-btn-primary" :disabled="upload.processing || renderingPdf" @click="sendUpload">
                    <Icon v-if="renderingPdf || upload.processing" icon="spinner" class="animate-spin" />
                    <Icon v-else icon="file-import" />
                    {{ renderingPdf ? 'Preparando páginas…' : upload.processing ? 'Importando…' : 'Importar PDF' }}
                </button>
            </div>
        </section>
    </div>

    <section v-if="s" class="s-card mt-[14px] p-4 text-[12.5px]">
        <h3 class="mb-2 text-[13px] font-bold">Resumen al {{ until }}<span v-if="s.from" class="font-normal text-muted"> · extractos desde {{ s.from }}</span></h3>
        <div class="s-table-wrap">
            <table class="w-full max-w-[560px]">
                <tbody>
                    <tr><td>Saldo en libros (auxiliar)</td><td class="text-right">{{ money(s.book) }}</td></tr>
                    <tr><td>(+) Movimientos del banco no registrados en libros</td><td class="text-right">{{ money(s.bank_only_sum) }}</td></tr>
                    <tr><td>(−) Movimientos en libros no reflejados en el extracto</td><td class="text-right">{{ money(s.book_only_sum) }}</td></tr>
                    <tr class="font-bold"><td class="border-t pt-1">Saldo conciliado</td><td class="border-t pt-1 text-right">{{ money(s.reconciled) }}</td></tr>
                    <tr><td>Saldo según extracto</td><td class="text-right">{{ money(s.statement) }}</td></tr>
                    <tr class="font-bold" :class="s.difference === 0 ? 'text-[#2e7d32]' : 'text-[#c62828]'">
                        <td>Diferencia</td><td class="text-right">{{ s.difference === null ? 'El extracto no trae saldo' : money(s.difference) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <div v-if="s" class="mt-[14px] grid gap-[14px] xl:grid-cols-2 [&>*]:min-w-0">
        <section class="s-card">
            <div class="flex flex-wrap items-center justify-between gap-2 px-4 pt-3">
                <h3 class="text-[13px] font-bold">En el extracto y no en libros ({{ bankOnly.length }})</h3>
                <div class="flex flex-wrap items-center justify-end gap-2">
                    <span v-if="selectedBank.length || selectedBook.length" class="text-[11px]" :class="matchDifference === 0 ? 'text-[#2e7d32]' : 'text-[#c62828]'" role="status">
                        Diferencia: {{ money(matchDifference) }}
                    </span>
                    <button type="button" class="s-btn s-btn-primary h-[28px]" :disabled="!canMatch || busy" @click="match"><Icon icon="link" /> {{ selectedBank.length && selectedBook.length ? 'Cruzar seleccionados' : 'Conciliar saldo cero' }} ({{ picked.bank.length }} + {{ picked.book.length }})</button>
                </div>
            </div>
            <p class="px-4 text-[11px] text-muted">Selecciona partidas de ambas listas con valores iguales o movimientos de un solo lado cuyo total sea cero. También puedes contabilizar una partida (4x1000, cuota de manejo, intereses...).</p>
            <label class="relative mx-4 mb-3 mt-2 block max-w-[360px]">
                <span class="sr-only">Filtrar movimientos del extracto</span>
                <Icon icon="magnifying-glass" class="absolute left-3 top-[10px] text-muted" />
                <input v-model="listSearch.bank" class="s-input h-[32px] pl-9 pr-9" placeholder="Filtrar por cualquier columna" />
                <button v-if="listSearch.bank" type="button" class="absolute right-2 top-[7px] text-muted" aria-label="Limpiar filtro del extracto" @click="listSearch.bank = ''"><Icon icon="xmark" /></button>
            </label>
            <div class="max-h-[560px] overflow-y-auto">
                <div class="s-table-wrap">
                    <table class="s-table">
                        <thead><tr>
                            <th><input type="checkbox" :checked="allVisibleSelected(bankOnly, picked.bank)" aria-label="Seleccionar o deseleccionar todos los movimientos visibles del extracto" @change="toggleVisible('bank', bankOnly, $event.target.checked)" /></th>
                            <th>Fecha</th><th>Descripción</th><th class="text-right">Valor</th><th>Contabilizar como</th><th></th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="l in bankOnly" :key="l.id" :class="picked.bank.includes(l.id) && 'bg-[#e0f2fe]'">
                                <td><input v-model="picked.bank" type="checkbox" :value="l.id" :aria-label="`Seleccionar movimiento del extracto ${l.date} ${l.description}`" /></td>
                                <td class="whitespace-nowrap">{{ l.date }}</td>
                                <td class="max-w-[220px]"><div class="truncate" :title="l.description">{{ l.description }}</div><div class="text-[10.5px] text-muted">{{ l.reference }} {{ l.branch }}</div></td>
                                <td class="whitespace-nowrap text-right" :class="l.amount < 0 && 'text-[#c62828]'">{{ money(l.amount) }}</td>
                                <td>
                                    <select v-model="concept[l.id]" class="s-input h-[26px] w-[150px] text-[11px]" @change="updatePostingConcept(l, $event.target.value)">
                                        <option v-for="c in concepts" :key="c.key" :value="c.key">{{ c.label }}</option>
                                        <option v-if="l.interbank" value="interbank">Interbancario - {{ l.interbank.bank_name }}</option>
                                    </select>
                                    <div v-if="concept[l.id] === 'other' || concept[l.id] === 'interbank'" class="mt-1 w-[180px] text-[11px]">
                                        <AccountPicker v-model="accountFor[l.id]" v-model:label="accountLabel[l.id]" />
                                    </div>
                                </td>
                                <td><button type="button" class="s-btn s-btn-outline h-[26px] px-2 text-[11px]" :disabled="busy || (concept[l.id] === 'interbank' && !accountFor[l.id])" @click="post(l)">Contabilizar</button></td>
                            </tr>
                            <tr v-if="!bankOnly.length"><td colspan="6" class="py-4 text-center text-muted">{{ listSearch.bank.trim() ? 'No se encontraron movimientos que coincidan.' : 'Todo el extracto está conciliado.' }}</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <section class="s-card">
            <h3 class="px-4 pt-3 text-[13px] font-bold">En libros y no en el extracto ({{ bookOnly.length }})</h3>
            <p class="px-4 text-[11px] text-muted">Cheques o pagos aún no cobrados y consignaciones en tránsito. Se resaltan los que tienen el mismo valor que alguna partida seleccionada.</p>
            <label class="relative mx-4 mb-3 mt-2 block max-w-[360px]">
                <span class="sr-only">Filtrar movimientos de libros</span>
                <Icon icon="magnifying-glass" class="absolute left-3 top-[10px] text-muted" />
                <input v-model="listSearch.book" class="s-input h-[32px] pl-9 pr-9" placeholder="Filtrar por cualquier columna" />
                <button v-if="listSearch.book" type="button" class="absolute right-2 top-[7px] text-muted" aria-label="Limpiar filtro de libros" @click="listSearch.book = ''"><Icon icon="xmark" /></button>
            </label>
            <div class="max-h-[560px] overflow-y-auto">
                <div class="s-table-wrap">
                    <table class="s-table">
                        <thead><tr>
                            <th><input type="checkbox" :checked="allVisibleSelected(bookOnly, picked.book)" aria-label="Seleccionar o deseleccionar todos los movimientos visibles de libros" @change="toggleVisible('book', bookOnly, $event.target.checked)" /></th>
                            <th>Fecha</th><th>Comprobante</th><th>Tercero</th><th class="text-right">Valor</th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="l in bookOnly" :key="l.id" :class="[picked.book.includes(l.id) && 'bg-[#e0f2fe]', sameAmount(l) && !picked.book.includes(l.id) && 'bg-[#fff8e1]']">
                                <td><input v-model="picked.book" type="checkbox" :value="l.id" :aria-label="`Seleccionar movimiento de libros ${l.date} ${l.document}`" /></td>
                                <td class="whitespace-nowrap">{{ l.date }}</td>
                                <td class="whitespace-nowrap">{{ l.document }}</td>
                                <td class="max-w-[200px] truncate" :title="l.contact">{{ l.contact }}</td>
                                <td class="whitespace-nowrap text-right" :class="l.amount < 0 && 'text-[#c62828]'">{{ money(l.amount) }}</td>
                            </tr>
                            <tr v-if="!bookOnly.length"><td colspan="5" class="py-4 text-center text-muted">{{ listSearch.book.trim() ? 'No se encontraron registros que coincidan.' : 'No hay registros pendientes.' }}</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    </div>

    <section v-if="matched.length" class="s-card mt-[14px]">
        <h3 class="px-4 pt-3 text-[13px] font-bold">Conciliados en el mes ({{ matched.length }})</h3>
        <div class="s-table-wrap">
            <table class="s-table">
                <thead><tr><th>Fecha extracto</th><th>Descripción</th><th class="text-right">Valor</th><th>Comprobante</th><th>Fecha libros</th><th>Tipo</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="m in matched" :key="m.match_group_id + '-' + m.id">
                        <td class="whitespace-nowrap">{{ m.date }}</td><td class="max-w-[260px] truncate">{{ m.description }}</td>
                        <td class="text-right">{{ money(m.amount) }}</td><td>{{ m.document }}</td><td>{{ m.book_date }}</td><td>{{ TYPES[m.match_type] ?? m.match_type }}</td>
                        <td><button type="button" class="s-btn-link text-[11px]" @click="unmatch(m)"><Icon icon="link-slash" /> Deshacer</button></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <section v-if="statements.length" class="s-card mt-[14px]">
        <h3 class="px-4 pt-3 text-[13px] font-bold">Extractos importados</h3>
        <div class="s-table-wrap">
            <table class="s-table">
                <thead><tr><th>Archivo</th><th>Formato</th><th>Periodo</th><th class="text-right">Movimientos</th><th class="text-right">Saldo inicial</th><th class="text-right">Saldo final</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="st in statements" :key="st.id">
                        <td>{{ st.file_name }}</td><td>{{ st.format }}<a v-if="st.ai_diagnostic_url" :href="st.ai_diagnostic_url" class="ml-2 underline">Descargar archivo JSON</a><a v-if="st.ai_transactions_excel_url" :href="st.ai_transactions_excel_url" class="ml-2 underline">Descargar Excel</a></td><td class="whitespace-nowrap">{{ st.period_from }} a {{ st.period_to }}</td>
                        <td class="text-right">{{ st.lines_count }}</td><td class="text-right">{{ money(st.opening_balance) }}</td><td class="text-right">{{ money(st.closing_balance) }}</td>
                        <td><button type="button" class="s-btn-link text-[11px] text-[#c62828]" @click="removeStatement(st)"><Icon icon="trash" /> Eliminar</button></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
</template>
