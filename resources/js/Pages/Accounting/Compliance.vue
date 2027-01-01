<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { confirmDialog } from '../../composables/dialog';
import PageHeader from '../../Components/PageHeader.vue';

/* Cumplimiento tributario: vencimientos con alertas, cuadre del periodo contra la DIAN y resumen del flujo de caja. */
const props = defineProps({
    deadlines: Array, check: Object, flow: Object, filters: Object, settings: Object, obligations: Object, statuses: Object, canEdit: Boolean,
    today: String, excludedDocuments: Array,
});
const money = (v) => (v === null || v === undefined ? '—' : '$' + Math.round(Number(v)).toLocaleString('es-CO'));
const amount = (v) => (v === null || v === undefined ? '—' : '$' + Number(v).toLocaleString('es-CO', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
const DECLARED = {
    iva: [['ingresos', 'Ingresos brutos declarados'], ['iva_generado', 'IVA generado'], ['iva_descontable', 'IVA descontable'], ['valor_pagar', 'Saldo a pagar']],
    otro: [['valor_pagar', 'Valor pagado']],
};
const declaredFields = (d) => DECLARED[d.obligation] ?? DECLARED.otro;

const editing = ref(null);
const draft = reactive({});
const busy = ref(false);
const opts = { preserveScroll: true, onStart: () => (busy.value = true), onFinish: () => (busy.value = false) };

const edit = (d) => {
    if (editing.value === d.id) return (editing.value = null);
    Object.assign(draft, { due_date: d.due_date, confirmed: d.confirmed, status: d.status, notes: d.notes ?? '', declared: { ...d.declared } });
    editing.value = d.id;
};
const save = (d) => router.put(`/contabilidad/cumplimiento/${d.id}`, { ...draft }, { ...opts, onSuccess: () => (editing.value = null) });
const remove = async (d) => (await confirmDialog(`¿Eliminar "${d.label}"?`)) && router.delete(`/contabilidad/cumplimiento/${d.id}`, opts);
const generate = () => router.post('/contabilidad/cumplimiento/generar', {}, opts);

const adding = ref(false);
const blank = () => ({ obligation: 'exogena', label: '', due_date: '', period_from: '', period_to: '', notes: '' });
const extra = reactive(blank());
const add = () => router.post('/contabilidad/cumplimiento', { ...extra }, { ...opts, onSuccess: () => { Object.assign(extra, blank()); adding.value = false; } });

const deadlineFilter = reactive({ status: 'pendientes', from: props.today, until: '60' });
const outstanding = (d) => d.status === 'pendiente' || (d.status === 'presentada' && Number(d.declared?.valor_pagar || 0) > 0);
const visibleDeadlines = computed(() => props.deadlines.filter((d) => {
    const overdue = outstanding(d) && d.left < 0;
    const withinHorizon = deadlineFilter.until === '90+' ? d.left > 90 : d.left <= Number(deadlineFilter.until);
    const matches = deadlineFilter.status === 'todos'
        || (deadlineFilter.status === 'vencidos' ? overdue
            : deadlineFilter.status === 'pendientes' ? outstanding(d) : d.status === deadlineFilter.status);
    return matches && ((['pendientes', 'vencidos'].includes(deadlineFilter.status) && overdue)
        || ((!deadlineFilter.from || d.due_date >= deadlineFilter.from) && withinHorizon));
}));

const exclusionsOpen = ref(false);
const exclusionFilter = reactive({ text: '', from: '', to: '' });
const exclusionSearch = ref('');
const searchResults = ref([]);
const searchError = ref('');
const exclusionError = ref('');
const searching = ref(false);
const normalize = (v) => String(v ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
const visibleExclusions = computed(() => props.excludedDocuments.filter((d) => {
    const text = [d.date, d.name, d.type, d.observations, d.debit, d.credit, amount(d.debit), amount(d.credit)].map(normalize).join(' ');
    return text.includes(normalize(exclusionFilter.text)) && (!exclusionFilter.from || (d.date && d.date >= exclusionFilter.from))
        && (!exclusionFilter.to || (d.date && d.date <= exclusionFilter.to));
}));
let searchSequence = 0;
watch(exclusionSearch, (value, _, onCleanup) => {
    const sequence = ++searchSequence;
    searchResults.value = [];
    searchError.value = '';
    searching.value = false;
    if (!value.trim()) return;
    searching.value = true;
    const timer = setTimeout(async () => {
        try {
            const response = await fetch(`/contabilidad/cumplimiento/buscar-comprobantes?q=${encodeURIComponent(value.trim())}`, { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('No fue posible buscar los comprobantes.');
            const results = await response.json();
            if (sequence === searchSequence) searchResults.value = results;
        } catch {
            if (sequence === searchSequence) searchError.value = 'No fue posible buscar los comprobantes. Inténtalo nuevamente.';
        } finally {
            if (sequence === searchSequence) searching.value = false;
        }
    }, 250);
    onCleanup(() => clearTimeout(timer));
});
const exclude = (d) => {
    exclusionError.value = '';
    router.post('/contabilidad/cumplimiento/excluidos', { kind: d.kind, id: d.id }, {
        ...opts, preserveState: true, onSuccess: () => { exclusionSearch.value = ''; },
        onError: (errors) => { exclusionError.value = Object.values(errors).join(' '); },
    });
};
const include = async (d) => {
    if (!await confirmDialog(`¿Volver a incluir "${d.name}" en el cuadre?`)) return;
    exclusionError.value = '';
    router.delete(`/contabilidad/cumplimiento/excluidos/${d.id}`, {
        ...opts, preserveState: true, onError: (errors) => { exclusionError.value = Object.values(errors).join(' '); },
    });
};

const period = reactive({ desde: props.filters.desde, hasta: props.filters.hasta });
const openExclusions = () => {
    exclusionFilter.from = period.desde;
    exclusionFilter.to = period.hasta;
    exclusionsOpen.value = true;
};
const iso = (d) => d.toISOString().slice(0, 10);
const preset = (kind) => {
    const now = new Date();
    let from, to;
    if (kind === 'mes') { from = new Date(now.getFullYear(), now.getMonth() - 1, 1); to = new Date(now.getFullYear(), now.getMonth(), 0); }
    if (kind === 'actual') { from = new Date(now.getFullYear(), now.getMonth(), 1); to = now; }
    if (kind === 'bimestre') { const s = now.getMonth() - (now.getMonth() % 2) - 2; from = new Date(now.getFullYear(), s, 1); to = new Date(now.getFullYear(), s + 2, 0); }
    period.desde = iso(from); period.hasta = iso(to); consult();
};
const consult = () => router.get('/contabilidad/cumplimiento', { desde: period.desde, hasta: period.hasta, meses: props.filters.meses }, { preserveScroll: true, preserveState: true });

const tone = (d) => {
    if (!outstanding(d)) return 'border-l-[#16a34a]';
    if (d.left < 0) return 'border-l-[#c62828]';
    if (d.left <= 5) return 'border-l-[#ffb020]';
    return 'border-l-[#0275b3]';
};
const leftText = (d) => (!outstanding(d) ? d.status_label : `${d.status === 'presentada' ? 'Presentada · ' : ''}${d.left < 0 ? `Venció hace ${-d.left} día${d.left === -1 ? '' : 's'}` : d.left === 0 ? 'Vence hoy' : `Faltan ${d.left} día${d.left === 1 ? '' : 's'}`}`);
</script>

<template>
    <Head title="Cumplimiento tributario" />
    <PageHeader title="Cumplimiento tributario" back="/contabilidad/mas-procesos">
        <template #actions>
            <Link href="/configuracion/ajustes/cumplimiento" class="s-btn s-btn-outline"><Icon icon="gear" /> Alertas y RADIAN</Link>
            <button v-if="canEdit" type="button" class="s-btn s-btn-primary" :disabled="busy" @click="generate"><Icon icon="calendar-days" /> Calcular vencimientos</button>
        </template>
    </PageHeader>

    <div v-if="!settings.enabled" class="mt-[12px] flex gap-[10px] rounded-[6px] border border-[#f0c36d] bg-[#fff8e6] p-[12px] text-[12.5px] text-[#7a4f00]">
        <Icon icon="triangle-exclamation" class="mt-[2px]" />
        <p>Las alertas por correo están apagadas. Actívalas y escribe a qué correos llegan en <Link href="/configuracion/ajustes/cumplimiento" class="font-semibold underline">Configuración &gt; Cumplimiento tributario</Link>.</p>
    </div>
    <p class="mt-[10px] text-[12px] text-muted">
        Último dígito del NIT: <b>{{ settings.digit ?? '—' }}</b> · IVA {{ (settings.iva_period || '').toLowerCase() }} · Acuses RADIAN automáticos: <b>{{ settings.radian_auto ? 'activos' : 'apagados' }}</b>.
        Las fechas marcadas como <i>sugeridas</i> salen de la regla del Decreto 2229 de 2023; confírmalas con el calendario oficial de la DIAN.
    </p>

    <!-- Vencimientos -->
    <section class="s-card mt-[14px] p-[14px] md:p-[18px]">
        <div class="flex items-center justify-between gap-2">
            <h2 class="text-[15px] font-bold text-ink">Vencimientos</h2>
            <button v-if="canEdit" type="button" class="s-btn-link text-[12.5px]" @click="adding = !adding"><Icon icon="plus" /> Agregar otra obligación</button>
        </div>

        <div class="mt-[10px] flex flex-wrap items-end gap-[10px] text-[12.5px]">
            <label class="flex flex-col gap-1">Estado
                <select v-model="deadlineFilter.status" class="s-input">
                    <option value="todos">Todos</option><option value="vencidos">Vencidos</option><option value="pendientes">Pendientes</option>
                    <option value="presentada">Presentados</option><option value="pagada">Presentado y pagado</option><option value="no_aplica">No aplica</option>
                </select>
            </label>
            <label class="flex flex-col gap-1">Fecha de vencimiento desde <input v-model="deadlineFilter.from" type="date" class="s-input" /></label>
                <label class="flex flex-col gap-1">Hasta
                    <select v-model="deadlineFilter.until" class="s-input">
                        <option value="30">30 días</option><option value="60">60 días</option><option value="90">90 días</option><option value="90+">+90 días</option>
                    </select>
                </label>
        </div>

        <form v-if="adding" class="mt-[10px] grid grid-cols-1 gap-[10px] rounded-[6px] border border-line bg-[#f8fafc] p-[12px] text-[12.5px] sm:grid-cols-2" @submit.prevent="add">
            <label class="flex flex-col gap-1">Obligación
                <select v-model="extra.obligation" class="s-input"><option v-for="(l, k) in obligations" :key="k" :value="k">{{ l }}</option></select>
            </label>
            <label class="flex flex-col gap-1">Descripción <input v-model="extra.label" class="s-input" placeholder="Ej.: Exógena año gravable 2026" required /></label>
            <label class="flex flex-col gap-1">Vence <input v-model="extra.due_date" type="date" class="s-input" required /></label>
            <div class="grid grid-cols-2 gap-[10px]">
                <label class="flex flex-col gap-1">Periodo desde <input v-model="extra.period_from" type="date" class="s-input" /></label>
                <label class="flex flex-col gap-1">hasta <input v-model="extra.period_to" type="date" class="s-input" /></label>
            </div>
            <div class="flex gap-2 sm:col-span-2"><button type="submit" class="s-btn s-btn-primary" :disabled="busy">Agregar</button><button type="button" class="s-btn s-btn-outline" @click="adding = false">Cancelar</button></div>
        </form>

        <p v-if="!visibleDeadlines.length" class="mt-[12px] text-[13px] text-muted">No hay vencimientos para los filtros seleccionados.</p>
        <ul class="mt-[10px] space-y-[8px]">
            <li v-for="d in visibleDeadlines" :key="d.id" class="rounded-[6px] border border-l-[4px] border-line bg-white" :class="tone(d)">
                <button type="button" class="flex w-full items-start justify-between gap-3 p-[10px] text-left" @click="canEdit && edit(d)">
                    <div class="min-w-0">
                        <p class="text-[13px] font-semibold text-ink">{{ d.label }}</p>
                        <p class="mt-[2px] text-[12px] text-muted">
                            {{ d.due_text }}
                            <span class="s-badge ml-1" :class="d.confirmed ? 's-badge-ok' : 's-badge-warn'">{{ d.confirmed ? 'Confirmada' : 'Sugerida' }}</span>
                        </p>
                    </div>
                    <span class="shrink-0 text-right text-[12px] font-semibold" :class="!outstanding(d) ? 'text-[#008a5c]' : d.left < 0 ? 'text-[#c62828]' : d.left <= 5 ? 'text-[#a86b00]' : 'text-primary'">{{ leftText(d) }}</span>
                </button>
                <form v-if="editing === d.id" class="grid grid-cols-1 gap-[10px] border-t border-line p-[10px] text-[12.5px] sm:grid-cols-2" @submit.prevent="save(d)">
                    <label class="flex flex-col gap-1">Fecha de vencimiento <input v-model="draft.due_date" type="date" class="s-input" required /></label>
                    <label class="flex flex-col gap-1">Estado
                        <select v-model="draft.status" class="s-input"><option v-for="(l, k) in statuses" :key="k" :value="k">{{ l }}</option></select>
                    </label>
                    <label class="flex items-center gap-2 sm:col-span-2"><input v-model="draft.confirmed" type="checkbox" class="accent-primary" /> Fecha confirmada con el calendario oficial de la DIAN</label>
                    <label v-for="[k, l] in declaredFields(d)" :key="k" class="flex flex-col gap-1">{{ l }}
                        <input v-model="draft.declared[k]" type="number" step="1" class="s-input" placeholder="0" />
                    </label>
                    <label class="flex flex-col gap-1 sm:col-span-2">Notas <textarea v-model="draft.notes" rows="2" class="s-input" placeholder="Número de formulario, quién la presentó…" /></label>
                    <div class="flex flex-wrap gap-2 sm:col-span-2">
                        <button type="submit" class="s-btn s-btn-primary" :disabled="busy">Guardar</button>
                        <button type="button" class="s-btn s-btn-outline" @click="editing = null">Cerrar</button>
                        <button v-if="!d.generated" type="button" class="s-btn s-btn-outline ml-auto border-danger text-danger" @click="remove(d)"><Icon icon="trash-can" /> Eliminar</button>
                    </div>
                </form>
            </li>
        </ul>
    </section>

    <!-- Cuadre con la DIAN -->
    <section class="s-card mt-[14px] p-[14px] md:p-[18px]">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-[15px] font-bold text-ink">Cuadre del periodo con la DIAN</h2>
            <button type="button" class="s-btn s-btn-outline" @click="openExclusions">Comprobantes excluidos</button>
        </div>
        <p class="mt-[2px] text-[12px] text-muted">Compara lo facturado y recibido electrónicamente con la contabilidad y con lo declarado, antes de que la DIAN haga el cruce.</p>
        <div class="mt-[10px] flex flex-wrap items-end gap-[10px] text-[12.5px]">
            <label class="flex flex-col gap-1">Desde <input v-model="period.desde" type="date" class="s-input w-[150px]" /></label>
            <label class="flex flex-col gap-1">Hasta <input v-model="period.hasta" type="date" class="s-input w-[150px]" /></label>
            <button type="button" class="s-btn s-btn-primary" @click="consult">Consultar</button>
            <div class="flex flex-wrap gap-[6px]">
                <button type="button" class="s-btn s-btn-outline h-[28px] px-[10px] text-[12px]" @click="preset('bimestre')">Bimestre anterior</button>
                <button type="button" class="s-btn s-btn-outline h-[28px] px-[10px] text-[12px]" @click="preset('mes')">Mes anterior</button>
                <button type="button" class="s-btn s-btn-outline h-[28px] px-[10px] text-[12px]" @click="preset('actual')">Este mes</button>
            </div>
        </div>

        <div class="mt-[12px] grid grid-cols-1 gap-[8px] lg:grid-cols-2">
            <div v-for="(r, i) in check.rows" :key="i" class="rounded-[6px] border p-[10px]" :class="r.ok ? 'border-[#cdebd9] bg-[#f4fbf7]' : 'border-[#f3c3c0] bg-[#fdf3f2]'">
                <div class="flex items-start justify-between gap-2">
                    <p class="text-[13px] font-semibold text-ink">{{ r.concept }}</p>
                    <span class="s-badge shrink-0" :class="r.ok ? 's-badge-ok' : 's-badge-danger'"><Icon :icon="r.ok ? 'circle-check' : 'circle-exclamation'" class="mr-1" />{{ r.ok ? 'Cuadra' : 'Revisar' }}</span>
                </div>
                <dl class="mt-[6px] grid grid-cols-3 gap-[6px] text-[12px]">
                    <div><dt class="text-muted">Documentos</dt><dd class="font-semibold">{{ i === 3 ? r.documents : money(r.documents) }}</dd></div>
                    <div><dt class="text-muted">Contabilidad</dt><dd class="font-semibold">{{ i === 3 ? r.ledger : money(r.ledger) }}</dd></div>
                    <div><dt class="text-muted">{{ i === 3 ? 'Sin registrar' : 'Declarado' }}</dt><dd class="font-semibold">{{ i === 3 ? r.diff : money(r.declared) }}</dd></div>
                </dl>
                <p v-if="!r.ok && i !== 3" class="mt-[4px] text-[12px] font-semibold text-[#b3261e]">Diferencia: {{ money(r.diff) }}</p>
                <p class="mt-[4px] text-[11.5px] text-muted">{{ r.note }}</p>
            </div>
        </div>
        <p v-if="!check.declared" class="mt-[8px] text-[12px] text-muted">Para comparar con lo declarado, abre el vencimiento de IVA del periodo y escribe los valores de la declaración.</p>

        <div v-if="check.unregistered.length" class="mt-[12px]">
            <h3 class="text-[13px] font-bold text-[#b3261e]">Facturas de proveedores que la DIAN ve y no están en la contabilidad ({{ check.unregistered.length }})</h3>
            <ul class="mt-[6px] divide-y divide-line rounded-[6px] border border-line text-[12px]">
                <li v-for="(u, i) in check.unregistered.slice(0, 30)" :key="i" class="flex flex-wrap justify-between gap-x-3 p-[8px]">
                    <span class="min-w-0"><b>{{ u.supplier_name }}</b> · {{ u.number }} · {{ u.issue_date }}</span><span class="font-semibold">{{ money(u.total) }}</span>
                </li>
            </ul>
            <Link href="/bandeja-dian" class="s-btn-link mt-[6px] inline-block text-[12.5px]">Ir a la Bandeja DIAN para registrarlas</Link>
        </div>
        <div class="mt-[12px] text-[12.5px]">
            <p v-if="!check.statements" class="text-[#a86b00]"><Icon icon="triangle-exclamation" /> No hay extracto bancario cargado para este periodo. <Link href="/bancos/conciliacion" class="underline">Cargar y conciliar</Link></p>
            <p v-for="u in check.unreconciled" :key="u.bank" class="text-[#a86b00]"><Icon icon="triangle-exclamation" /> {{ u.bank }}: {{ u.n }} movimientos del extracto sin conciliar ({{ money(u.total) }}).</p>
        </div>
    </section>

    <div v-if="exclusionsOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-[12px]" @click.self="exclusionsOpen = false">
        <section role="dialog" aria-modal="true" aria-labelledby="excluded-title" class="s-card flex max-h-[90vh] w-full max-w-[1100px] flex-col p-[14px]">
            <div class="flex items-center justify-between gap-2">
                <h2 id="excluded-title" class="text-[15px] font-bold text-ink">Comprobantes excluidos del cuadre</h2>
                <button type="button" class="s-btn s-btn-outline" @click="exclusionsOpen = false">Cerrar</button>
            </div>
            <p class="mt-1 text-[12px] text-muted">Excluye los comprobantes de liquidacion, pago y saldos a favor. La exclusión aplica al comprobante completo solo en el cuadre, según su fecha contable.</p>
            <div v-if="canEdit" class="mt-[10px] text-[12.5px]">
                <label class="flex max-w-[420px] flex-col gap-1">Buscar comprobante o recibo de pago por número
                    <input v-model="exclusionSearch" type="search" class="s-input" placeholder="Ej.: CC-6-1 o RP-1-1" />
                </label>
                <p v-if="searching" class="mt-1 text-muted">Buscando…</p>
                <p v-else-if="searchError" class="mt-1 text-danger" role="alert">{{ searchError }}</p>
                <ul v-else-if="exclusionSearch.trim()" class="mt-1 max-h-[140px] overflow-auto rounded border border-line">
                    <li v-for="d in searchResults" :key="`${d.kind}-${d.id}`" class="border-b border-line last:border-0">
                        <button type="button" class="w-full p-2 text-left hover:bg-[#f4f8fa]" :disabled="busy" @click="exclude(d)">{{ d.date }} · {{ d.name }} · {{ d.type }} — Agregar</button>
                    </li>
                    <li v-if="!searchResults.length" class="p-2 text-muted">No se encontraron comprobantes.</li>
                </ul>
            </div>
            <p v-if="exclusionError" class="mt-2 text-[12px] text-danger" role="alert">{{ exclusionError }}</p>
            <div class="mt-[10px] flex flex-wrap items-end gap-[10px] text-[12.5px]">
                <label class="flex flex-col gap-1">Filtrar lista <input v-model="exclusionFilter.text" type="search" class="s-input" placeholder="Buscar en todas las columnas" /></label>
                <label class="flex flex-col gap-1">Desde <input v-model="exclusionFilter.from" type="date" class="s-input" /></label>
                <label class="flex flex-col gap-1">Hasta <input v-model="exclusionFilter.to" type="date" class="s-input" /></label>
            </div>
            <div class="mt-[10px] min-h-0 overflow-auto">
                <table class="s-table w-full min-w-[700px] text-[12px]">
                    <thead><tr><th>Fecha</th><th>Comprobante</th><th>Tipo</th><th>Observaciones</th><th class="text-right">Débitos</th><th class="text-right">Créditos</th><th v-if="canEdit"></th></tr></thead>
                    <tbody>
                        <tr v-for="d in visibleExclusions" :key="d.id">
                            <td>{{ d.date ?? '—' }}</td><td>{{ d.name }} <span v-if="d.annulled" class="text-danger">(anulado o no disponible)</span></td>
                            <td>{{ d.type }}</td><td>{{ d.observations }}</td><td class="text-right">{{ amount(d.debit) }}</td><td class="text-right">{{ amount(d.credit) }}</td>
                            <td v-if="canEdit"><button type="button" class="s-btn-link text-danger" :disabled="busy" @click="include(d)">Quitar exclusión</button></td>
                        </tr>
                        <tr v-if="!visibleExclusions.length"><td :colspan="canEdit ? 7 : 6" class="text-muted">No hay comprobantes para los filtros seleccionados.</td></tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <!-- Flujo de caja -->
    <section class="s-card mt-[14px] p-[14px] md:p-[18px]">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-[15px] font-bold text-ink">Flujo de caja de las próximas semanas</h2>
            <div class="flex flex-wrap gap-3 text-[12.5px]">
                <Link href="/contabilidad/flujo-caja" class="s-btn-link">Ver detalle</Link>
                <Link href="/contabilidad/margen-productos" class="s-btn-link">Margen por producto</Link>
            </div>
        </div>
        <p class="mt-[4px] text-[12px] text-muted">Hoy en caja y bancos: <b class="text-ink">{{ money(flow.opening) }}</b> · Vencido por cobrar {{ money(flow.overdue_in) }} · por pagar {{ money(flow.overdue_out) }}</p>
        <div class="s-table-wrap mt-[8px]">
            <table class="s-table text-[12px]">
                <thead><tr><th>Semana</th><th class="text-right">Cobros</th><th class="text-right">Pagos</th><th class="text-right">Saldo</th></tr></thead>
                <tbody>
                    <tr v-for="r in flow.rows" :key="r.week" :class="r.balance < 0 && 'bg-[#fdecec] text-[#b3261e]'">
                        <td>{{ r.week }}</td><td class="text-right">{{ money(r.in) }}</td><td class="text-right">{{ money(r.out) }}</td><td class="text-right font-semibold">{{ money(r.balance) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
</template>
