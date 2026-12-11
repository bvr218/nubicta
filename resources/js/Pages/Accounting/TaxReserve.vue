<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import PageHeader from '../../Components/PageHeader.vue';

/* Reserva de impuestos: lo que se le debe a la DIAN contra lo guardado en la cuenta de reserva. "Esta semana separa $X". */
const props = defineProps({ summary: Object, settings: Object, ivaPeriods: Array, bankAccounts: Array, canConfigure: Boolean, canSeparate: Boolean });
const money = (v) => '$' + Math.round(Number(v || 0)).toLocaleString('es-CO');
const day = (d) => (d ? new Date(d + 'T12:00:00').toLocaleDateString('es-CO', { day: 'numeric', month: 'short', year: 'numeric' }) : '—');
const busy = ref(false);
const opts = { preserveScroll: true, onStart: () => (busy.value = true), onFinish: () => (busy.value = false) };
const s = computed(() => props.summary);

/* "Ya separé": traslado de la cuenta operativa a una de reserva. */
const reserveIds = computed(() => props.settings.accounts);
const sep = reactive({ open: false, from_id: null, to_id: null, value: 0, date: '' });
const openSep = () => Object.assign(sep, {
    open: true, value: Math.round(s.value.missing), date: s.value.date,
    to_id: reserveIds.value[0] ?? null, from_id: props.bankAccounts.find((b) => !reserveIds.value.includes(b.id))?.id ?? null,
});
const saveSep = () => router.post('/contabilidad/reserva-impuestos/separar', { from_id: sep.from_id, to_id: sep.to_id, value: sep.value, date: sep.date },
    { ...opts, onSuccess: () => (sep.open = false) });

/* Ajustes: cuentas de reserva, correo semanal y destinatarios. */
const cfg = reactive({ open: !props.settings.accounts.length && props.canConfigure, enabled: props.settings.enabled, accounts: [...props.settings.accounts], emails: props.settings.own_emails, iva_period: props.settings.iva_period });
const saveCfg = () => router.post('/contabilidad/reserva-impuestos/ajustes', { enabled: cfg.enabled, accounts: cfg.accounts, emails: cfg.emails, iva_period: cfg.iva_period }, opts);
</script>

<template>
    <Head title="Reserva de impuestos" />
    <PageHeader title="Reserva de impuestos" back="/contabilidad/mas-procesos">
        <template #actions>
            <button v-if="canSeparate && settings.accounts.length" type="button" class="s-btn s-btn-primary" :disabled="busy" @click="openSep"><Icon icon="coins" /> Ya separé</button>
            <button v-if="canConfigure" type="button" class="s-btn s-btn-outline" @click="cfg.open = !cfg.open"><Icon icon="gear" /> Ajustes</button>
        </template>
    </PageHeader>

    <section class="s-card mt-[12px] p-[18px]" :class="s.urgent ? 'border-[#c62828] bg-[#fdecea]' : ''">
        <div v-if="s.urgent" class="mb-[6px] text-[12px] font-bold tracking-wide text-[#c62828]">URGENTE · hay un vencimiento cercano o vencido y falta plata en la reserva</div>
        <div class="text-[13px] text-muted">Corte {{ day(s.date) }}</div>
        <div v-if="s.missing > 0" class="mt-[2px] text-[26px] font-bold text-ink">Esta semana separa <span :class="s.urgent ? 'text-[#c62828]' : 'text-[#0275b3]'">{{ money(s.missing) }}</span></div>
        <div v-else class="mt-[2px] text-[26px] font-bold text-[#008a5c]">Vas al día: la reserva cubre lo que se debe a la DIAN</div>
        <p v-if="!settings.accounts.length" class="mt-[6px] text-[12.5px] text-[#7a4f00]">Aún no tienes cuenta de reserva: márcala en Ajustes para que nubicta descuente lo que ya separaste.</p>
        <p class="mt-[6px] text-[12px] text-muted">Contabilidad de bancos al día hasta {{ day(s.last_bank_date) }}. Una transferencia a la reserva solo cuenta cuando se registra (botón «Ya separé»).</p>
    </section>

    <section class="s-card mt-[12px] overflow-x-auto">
        <table class="w-full text-[13px]">
            <tbody>
                <tr v-for="o in s.obligations" :key="o.key" class="border-b border-[#eee]">
                    <td class="p-[8px]">
                        <div class="font-semibold text-ink">{{ o.label }} por pagar</div>
                        <div class="text-[12px] text-muted">
                            <template v-if="o.due_date">{{ o.due_label }} · <span :class="o.days_left < 0 ? 'font-semibold text-[#c62828]' : ''">{{ o.days_left < 0 ? `venció el ${day(o.due_date)} (hace ${-o.days_left} días)` : `vence ${day(o.due_date)} (${o.days_left} días)` }}</span></template>
                            <template v-else>Sin vencimiento calculado (revisa el NIT en los datos de la empresa)</template>
                        </div>
                        <div v-if="o.credit_balance > 0" class="text-[12px] text-[#008a5c]">Saldo a favor {{ money(o.credit_balance) }}</div>
                    </td>
                    <td class="whitespace-nowrap p-[8px] text-right align-top font-semibold">{{ money(o.owed) }}</td>
                </tr>
                <tr class="border-b border-[#eee] font-semibold"><td class="p-[8px]">Total a tener</td><td class="p-[8px] text-right">{{ money(s.total) }}</td></tr>
                <tr v-for="r in s.reserve_accounts" :key="r.id" class="border-b border-[#eee]"><td class="p-[8px] text-muted">En la reserva · {{ r.name }}</td><td class="p-[8px] text-right">{{ money(r.balance) }}</td></tr>
                <tr class="font-bold"><td class="p-[8px]">Falta</td><td class="p-[8px] text-right" :class="s.missing > 0 ? 'text-[#c62828]' : 'text-[#008a5c]'">{{ money(s.missing) }}</td></tr>
            </tbody>
        </table>
    </section>

    <section v-if="s.vat_months.length" class="s-card mt-[12px] overflow-x-auto">
        <h2 class="p-[10px] pb-0 text-[14px] font-bold text-ink">IVA {{ settings.iva_period.toLowerCase() }} {{ day(s.vat_period.from) }} – {{ day(s.vat_period.to) }}</h2>
        <p v-if="canConfigure" class="px-[10px] text-[12px] text-muted">¿Tu IVA no es {{ settings.iva_period.toLowerCase() }}? Cámbialo en <button type="button" class="text-primary underline" @click="cfg.open = true">Ajustes</button>.</p>
        <table class="w-full min-w-[560px] text-[13px]">
            <thead class="text-left text-[12px] text-muted">
                <tr><th class="p-[8px]">Mes</th><th class="p-[8px] text-right">Generado</th><th class="p-[8px] text-right">Descontable</th><th class="p-[8px] text-right">Neto</th><th class="p-[8px] text-right">Acumulado</th></tr>
            </thead>
            <tbody>
                <tr v-for="m in s.vat_months" :key="m.month" class="border-t border-[#eee]">
                    <td class="p-[8px]">{{ m.label }}</td>
                    <td class="p-[8px] text-right">{{ money(m.generated) }}</td>
                    <td class="p-[8px] text-right">{{ money(m.deductible) }}</td>
                    <td class="p-[8px] text-right">{{ money(m.net) }}</td>
                    <td class="p-[8px] text-right font-semibold">{{ money(m.cumulative) }}</td>
                </tr>
            </tbody>
        </table>
        <p class="p-[10px] text-[12.5px] text-muted">Estimado al cierre del periodo al ritmo actual: <b class="text-ink">{{ money(s.vat_projection) }}</b></p>
    </section>

    <section v-if="s.withholding_detail.length" class="s-card mt-[12px] p-[10px]">
        <h2 class="text-[14px] font-bold text-ink">Retención causada este mes</h2>
        <div v-for="w in s.withholding_detail" :key="w.account_code" class="flex justify-between border-t border-[#eee] py-[6px] text-[13px]">
            <span>{{ w.account_code }} · {{ w.name }}</span><span>{{ money(w.value) }}</span>
        </div>
    </section>

    <section v-if="cfg.open && canConfigure" class="s-card mt-[12px] p-[14px]">
        <h2 class="text-[14px] font-bold text-ink">Ajustes de la reserva</h2>
        <div class="mt-[8px] text-[12px] text-muted">Cuentas bancarias de reserva (donde se guarda la plata de impuestos)</div>
        <label v-for="b in bankAccounts" :key="b.id" class="mt-[4px] flex items-center gap-[6px] text-[13px]">
            <input v-model="cfg.accounts" type="checkbox" :value="b.id" /> {{ b.name }}
        </label>
        <label class="mt-[10px] block text-[12px] text-muted">Periodicidad del IVA (también cambia los vencimientos de Cumplimiento tributario)
            <select v-model="cfg.iva_period" class="s-input mt-[2px] block w-full">
                <option v-for="p in ivaPeriods" :key="p" :value="p">{{ p }}</option>
            </select>
        </label>
        <label class="mt-[10px] flex items-center gap-[6px] text-[13px]"><input v-model="cfg.enabled" type="checkbox" /> Enviar cada lunes el correo «Esta semana separa $X»</label>
        <label class="mt-[8px] block text-[12px] text-muted">Correos que lo reciben (separados por coma; vacío = los de Cumplimiento tributario)
            <input v-model="cfg.emails" type="text" class="s-input mt-[2px] block w-full" />
        </label>
        <div class="mt-[10px] flex justify-end"><button type="button" class="s-btn s-btn-primary" :disabled="busy" @click="saveCfg">Guardar</button></div>
    </section>

    <div v-if="sep.open" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-[12px]" @click.self="sep.open = false">
        <div class="s-card w-full max-w-[460px] p-[18px]">
            <h2 class="text-[15px] font-bold text-ink">Ya separé plata para la DIAN</h2>
            <label class="mt-[10px] block text-[12px] text-muted">Desde
                <select v-model="sep.from_id" class="s-input mt-[2px] block w-full">
                    <option v-for="b in bankAccounts.filter((x) => x.id !== sep.to_id)" :key="b.id" :value="b.id">{{ b.name }}</option>
                </select>
            </label>
            <label class="mt-[8px] block text-[12px] text-muted">Hacia la reserva
                <select v-model="sep.to_id" class="s-input mt-[2px] block w-full">
                    <option v-for="b in bankAccounts.filter((x) => reserveIds.includes(x.id))" :key="b.id" :value="b.id">{{ b.name }}</option>
                </select>
            </label>
            <div class="mt-[8px] flex gap-[8px]">
                <label class="flex-1 text-[12px] text-muted">Valor<input v-model.number="sep.value" type="number" min="1" class="s-input mt-[2px] block w-full" /></label>
                <label class="flex-1 text-[12px] text-muted">Fecha<input v-model="sep.date" type="date" class="s-input mt-[2px] block w-full" /></label>
            </div>
            <div class="mt-[14px] flex justify-end gap-[8px]">
                <button type="button" class="s-btn s-btn-outline" @click="sep.open = false">Cancelar</button>
                <button type="button" class="s-btn s-btn-primary" :disabled="busy || !sep.from_id || !sep.to_id || !(sep.value > 0)" @click="saveSep">Registrar traslado</button>
            </div>
        </div>
    </div>
</template>
