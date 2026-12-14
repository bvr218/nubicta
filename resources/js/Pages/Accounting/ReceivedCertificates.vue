<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '../../Components/PageHeader.vue';

/* Certificados de retención por recibir: clientes que nos practicaron retenciones en el año, solicitud por correo y control de recibidos. */
const props = defineProps({ year: Number, rows: Array, cc: Array, statuses: Object, mailReady: Boolean, canEdit: Boolean });
const money = (v) => '$' + Math.round(Number(v || 0)).toLocaleString('es-CO');
const busy = ref(false);
const opts = { preserveScroll: true, onStart: () => (busy.value = true), onFinish: () => (busy.value = false) };

const anio = ref(props.year);
const consult = () => router.get('/contabilidad/certificados-por-recibir', { anio: anio.value }, { preserveScroll: true });

const totals = computed(() => props.rows.reduce((t, r) => ({ renta: t.renta + r.renta, iva: t.iva + r.iva, ica: t.ica + r.ica, total: t.total + r.total }), { renta: 0, iva: 0, ica: 0, total: 0 }));
const pending = computed(() => props.rows.filter((r) => r.status !== 'recibido'));
const pendingWithEmail = computed(() => pending.value.filter((r) => r.email));

/* Diálogo de solicitud: uno (destinatario y copias editables) o todos los pendientes. */
const ask = reactive({ open: false, rows: [], to: '', cc: '' });
const openAsk = (rows) => Object.assign(ask, { open: true, rows, to: rows.length === 1 ? rows[0].email : '', cc: props.cc.join(', ') });
const ccList = () => ask.cc.split(/[,;\s]+/).map((e) => e.trim()).filter(Boolean);
const send = () => router.post('/contabilidad/certificados-por-recibir/solicitar',
    { anio: props.year, contact_ids: ask.rows.map((r) => r.contact_id), to: ask.rows.length === 1 ? ask.to : null, cc: ccList() },
    { ...opts, onSuccess: () => (ask.open = false) });

/* Marcar recibido: valor certificado y PDF. */
const rec = reactive({ id: null, amount: '', file: null, notes: '' });
const openRec = (r) => Object.assign(rec, { id: rec.id === r.contact_id ? null : r.contact_id, amount: r.certified_amount ?? r.total, file: null, notes: '' });
const saveRec = (r) => router.post(`/contabilidad/certificados-por-recibir/${r.contact_id}/recibido`,
    { anio: props.year, certified_amount: rec.amount, file: rec.file, notes: rec.notes },
    { ...opts, forceFormData: true, onSuccess: () => (rec.id = null) });
const reopen = (r) => router.post(`/contabilidad/certificados-por-recibir/${r.contact_id}/pendiente`, { anio: props.year }, opts);

const badge = (r) => (r.status === 'recibido' ? (r.mismatch ? 'bg-[#fdecea] text-[#c62828]' : 'bg-[#e6f6ee] text-[#008a5c]') : r.status === 'solicitado' ? 'bg-[#e7f1fa] text-[#0275b3]' : 'bg-[#fff4e0] text-[#a86b00]');
const label = (r) => (r.status === 'recibido' && r.mismatch ? 'No cuadra' : props.statuses[r.status]);
</script>

<template>
    <Head title="Certificados de retención por recibir" />
    <PageHeader title="Certificados de retención por recibir" back="/contabilidad/mas-procesos">
        <template #actions>
            <Link href="/configuracion/ajustes/certificados_retencion" class="s-btn s-btn-outline"><Icon icon="gear" /> Correo y copias</Link>
            <button v-if="canEdit && pendingWithEmail.length" type="button" class="s-btn s-btn-primary" :disabled="busy || !mailReady" @click="openAsk(pendingWithEmail)">
                <Icon icon="paper-plane" /> Pedir a todos los pendientes ({{ pendingWithEmail.length }})
            </button>
        </template>
    </PageHeader>

    <p class="mt-[10px] text-[12.5px] text-muted">
        Clientes que le practicaron retenciones a la empresa en el año (cuentas 135515 renta, 135517 IVA y 135518 ICA). Son los mismos datos del formato 1003 de la exógena.
        Los certificados se piden a comienzo del año siguiente; los agentes de retención los expiden a más tardar en marzo.
    </p>
    <div v-if="!mailReady" class="mt-[10px] rounded-[6px] border border-[#f0c36d] bg-[#fff8e6] p-[10px] text-[12.5px] text-[#7a4f00]">
        La empresa no tiene un correo de envío configurado. Configúralo en Configuración &gt; Desbloqueo de correos para poder pedir certificados.
    </div>

    <div class="mt-[12px] flex flex-wrap items-end gap-[8px]">
        <label class="text-[12px] text-muted">Año gravable
            <input v-model.number="anio" type="number" min="2000" max="2100" class="s-input mt-[2px] block w-[110px]" @keyup.enter="consult" />
        </label>
        <button type="button" class="s-btn s-btn-outline" @click="consult">Consultar</button>
        <span class="ml-auto text-[12.5px] text-muted">{{ rows.length }} cliente{{ rows.length === 1 ? '' : 's' }} · {{ pending.length }} pendiente{{ pending.length === 1 ? '' : 's' }} · total retenido <b class="text-ink">{{ money(totals.total) }}</b></span>
    </div>

    <section class="s-card mt-[12px] overflow-x-auto">
        <table class="w-full min-w-[860px] text-[13px]">
            <thead class="bg-[#f5f6f7] text-left text-[12px] text-muted">
                <tr>
                    <th class="p-[8px]">Cliente</th>
                    <th class="p-[8px] text-right">Retefuente</th>
                    <th class="p-[8px] text-right">ReteIVA</th>
                    <th class="p-[8px] text-right">ReteICA</th>
                    <th class="p-[8px] text-right">Total</th>
                    <th class="p-[8px]">Estado</th>
                    <th class="p-[8px]">Última solicitud</th>
                    <th class="p-[8px]"></th>
                </tr>
            </thead>
            <tbody>
                <tr v-if="!rows.length"><td colspan="8" class="p-[16px] text-center text-muted">Nadie le practicó retenciones a la empresa en {{ year }}.</td></tr>
                <template v-for="r in rows" :key="r.contact_id">
                    <tr class="border-t border-[#eee] align-top">
                        <td class="p-[8px]">
                            <div class="font-semibold text-ink">{{ r.name }}</div>
                            <div class="text-[12px] text-muted">{{ r.identification }} · <span :class="r.email ? '' : 'text-[#c62828]'">{{ r.email || 'sin correo' }}</span></div>
                            <div v-for="a in r.attachments" :key="a.id" class="text-[12px]"><a :href="a.url" target="_blank" class="s-btn-link"><Icon icon="paperclip" /> {{ a.name }}</a></div>
                        </td>
                        <td class="p-[8px] text-right">{{ r.renta ? money(r.renta) : '—' }}<div v-if="r.base_renta" class="text-[11px] text-muted">base {{ money(r.base_renta) }}</div></td>
                        <td class="p-[8px] text-right">{{ r.iva ? money(r.iva) : '—' }}<div v-if="r.base_iva" class="text-[11px] text-muted">base {{ money(r.base_iva) }}</div></td>
                        <td class="p-[8px] text-right">{{ r.ica ? money(r.ica) : '—' }}<div v-if="r.base_ica" class="text-[11px] text-muted">base {{ money(r.base_ica) }}</div></td>
                        <td class="p-[8px] text-right font-semibold">{{ money(r.total) }}</td>
                        <td class="p-[8px]">
                            <span class="rounded-[10px] px-[8px] py-[2px] text-[12px] font-semibold" :class="badge(r)">{{ label(r) }}</span>
                            <div v-if="r.status === 'recibido'" class="mt-[2px] text-[11px] text-muted">certifica {{ money(r.certified_amount) }}</div>
                        </td>
                        <td class="p-[8px] text-[12px] text-muted">
                            <template v-if="r.requested_at">{{ r.requested_at }} <span v-if="r.request_count > 1">({{ r.request_count }} envíos)</span></template>
                            <template v-else>—</template>
                        </td>
                        <td class="whitespace-nowrap p-[8px] text-right">
                            <template v-if="canEdit">
                                <button v-if="r.status !== 'recibido'" type="button" class="s-btn-link text-[12.5px]" :disabled="busy || !mailReady" @click="openAsk([r])">
                                    <Icon icon="paper-plane" /> {{ r.status === 'solicitado' ? 'Recordar' : 'Pedir' }}
                                </button>
                                <button type="button" class="s-btn-link ml-[10px] text-[12.5px]" @click="openRec(r)"><Icon icon="file-circle-check" /> {{ r.status === 'recibido' ? 'Corregir' : 'Recibido' }}</button>
                                <button v-if="r.status === 'recibido'" type="button" class="s-btn-link ml-[10px] text-[12.5px]" :disabled="busy" @click="reopen(r)">Reabrir</button>
                            </template>
                        </td>
                    </tr>
                    <tr v-if="rec.id === r.contact_id" class="bg-[#fafbfc]">
                        <td colspan="8" class="p-[10px]">
                            <div class="flex flex-wrap items-end gap-[10px]">
                                <label class="text-[12px] text-muted">Valor total certificado
                                    <input v-model="rec.amount" type="number" step="0.01" min="0" class="s-input mt-[2px] block w-[160px]" />
                                </label>
                                <label class="text-[12px] text-muted">Certificado (PDF o imagen)
                                    <input type="file" accept=".pdf,.jpg,.jpeg,.png" class="mt-[2px] block text-[12px]" @change="rec.file = $event.target.files[0] ?? null" />
                                </label>
                                <label class="min-w-[200px] flex-1 text-[12px] text-muted">Nota
                                    <input v-model="rec.notes" type="text" class="s-input mt-[2px] block w-full" />
                                </label>
                                <button type="button" class="s-btn s-btn-primary" :disabled="busy || rec.amount === ''" @click="saveRec(r)">Guardar</button>
                                <button type="button" class="s-btn s-btn-outline" @click="rec.id = null">Cancelar</button>
                            </div>
                            <p class="mt-[6px] text-[12px] text-muted">En contabilidad hay {{ money(r.total) }}. Si el certificado dice otra cosa, queda marcado «No cuadra» para revisarlo.</p>
                        </td>
                    </tr>
                </template>
            </tbody>
            <tfoot v-if="rows.length" class="border-t-2 border-[#ddd] font-semibold">
                <tr>
                    <td class="p-[8px]">Total</td>
                    <td class="p-[8px] text-right">{{ money(totals.renta) }}</td>
                    <td class="p-[8px] text-right">{{ money(totals.iva) }}</td>
                    <td class="p-[8px] text-right">{{ money(totals.ica) }}</td>
                    <td class="p-[8px] text-right">{{ money(totals.total) }}</td>
                    <td colspan="3"></td>
                </tr>
            </tfoot>
        </table>
    </section>

    <div v-if="ask.open" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-[12px]" @click.self="ask.open = false">
        <div class="s-card w-full max-w-[520px] p-[18px]">
            <h2 class="text-[15px] font-bold text-ink">
                {{ ask.rows.length === 1 ? `Pedir certificado ${year} a ${ask.rows[0].name}` : `Pedir certificado ${year} a ${ask.rows.length} clientes` }}
            </h2>
            <label v-if="ask.rows.length === 1" class="mt-[12px] block text-[12px] text-muted">Para
                <input v-model="ask.to" type="email" class="s-input mt-[2px] block w-full" />
            </label>
            <p v-else class="mt-[10px] text-[12.5px] text-muted">Cada cliente recibe su propio correo, a la dirección registrada en su ficha, con su tabla de retenciones.</p>
            <label class="mt-[10px] block text-[12px] text-muted">Con copia a (separados por coma)
                <input v-model="ask.cc" type="text" class="s-input mt-[2px] block w-full" />
            </label>
            <div class="mt-[14px] flex justify-end gap-[8px]">
                <button type="button" class="s-btn s-btn-outline" @click="ask.open = false">Cancelar</button>
                <button type="button" class="s-btn s-btn-primary" :disabled="busy || (ask.rows.length === 1 && !ask.to)" @click="send"><Icon icon="paper-plane" /> Enviar</button>
            </div>
        </div>
    </div>
</template>
