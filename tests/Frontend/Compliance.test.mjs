import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { compileScript, parse } from '@vue/compiler-sfc';

const source = await readFile('resources/js/Pages/Accounting/Compliance.vue', 'utf8');
const { descriptor } = parse(source);
const script = compileScript(descriptor, { id: 'compliance-test' }).content
    .replace(/from (['"])vue\1/g, `from '${import.meta.resolve('vue')}'`)
    .replace("import { Head, Link, router } from '@inertiajs/vue3';", 'const Head = {}, Link = {}, router = {};')
    .replace("import { confirmDialog } from '../../composables/dialog';", 'const confirmDialog = () => true;')
    .replace("import PageHeader from '../../Components/PageHeader.vue';", 'const PageHeader = {};');
const { default: Compliance } = await import(`data:text/javascript;base64,${Buffer.from(script).toString('base64')}`);

const setup = (extra = {}) => Compliance.setup({
    today: '2026-03-10', filters: { desde: '2026-03-01', hasta: '2026-03-31' }, deadlines: [], excludedDocuments: [],
    ...extra,
}, { expose() {} });

test('deadline filters include overdue items regardless of the starting date and only filed items with a positive balance', () => {
    const deadline = (label, status, due_date, left, declared = {}) => ({ label, status, due_date, left, declared });
    const state = setup({ deadlines: [
        deadline('overdue', 'pendiente', '2026-01-01', -68),
        deadline('future', 'pendiente', '2026-03-12', 2),
        deadline('filed owed', 'presentada', '2026-03-01', -9, { valor_pagar: 10 }),
        deadline('filed zero', 'presentada', '2026-03-12', 2, { valor_pagar: 0 }),
        deadline('filed missing', 'presentada', '2026-03-12', 2),
        deadline('paid', 'pagada', '2026-03-12', 2, { valor_pagar: 10 }),
        deadline('not applicable', 'no_aplica', '2026-03-12', 2),
    ] });
    const labels = () => state.visibleDeadlines.value.map((d) => d.label);
    assert.deepEqual(labels(), ['overdue', 'future', 'filed owed']);
    state.deadlineFilter.from = '2026-04-01';
    assert.deepEqual(labels(), ['overdue', 'filed owed']);
    state.deadlineFilter.status = 'vencidos';
    assert.deepEqual(labels(), ['overdue', 'filed owed']);
    state.deadlineFilter.status = 'presentada';
    state.deadlineFilter.from = '2026-03-01';
    assert.deepEqual(labels(), ['filed owed', 'filed zero', 'filed missing']);
    state.deadlineFilter.status = 'todos';
    state.deadlineFilter.from = '2026-03-12';
    assert.deepEqual(labels(), ['future', 'filed zero', 'filed missing', 'paid', 'not applicable']);
});

test('deadline horizon is cumulative through 30, 60 and 90 days, then shows deadlines beyond 90 days', () => {
    const dateIn = (days) => new Date(Date.UTC(2026, 2, 10 + days)).toISOString().slice(0, 10);
    const state = setup({ deadlines: [
        { label: 'overdue', status: 'pendiente', due_date: '2026-03-09', left: -1 },
        ...[30, 31, 60, 61, 90, 91].map((left) => ({
            label: `${left}`, status: 'pendiente', due_date: dateIn(left), left,
        })),
    ] });
    const labels = () => state.visibleDeadlines.value.map((d) => d.label);
    assert.deepEqual(labels(), ['overdue', '30', '31', '60']);
    state.deadlineFilter.until = '30';
    assert.deepEqual(labels(), ['overdue', '30']);
    state.deadlineFilter.until = '90';
    assert.deepEqual(labels(), ['overdue', '30', '31', '60', '61', '90']);
    state.deadlineFilter.until = '90+';
    assert.deepEqual(labels(), ['overdue', '91']);
    state.deadlineFilter.status = 'todos';
    assert.deepEqual(labels(), ['91']);
});

test('excluded documents can be filtered by any displayed column and by date range', () => {
    const state = setup({ excludedDocuments: [
        { date: '2026-02-28', name: 'CC-6-1', type: 'Comprobante contable', observations: 'Saldo a favor', debit: 15532.41, credit: 15532.41 },
        { date: '2026-03-15', name: 'RP-1-2', type: 'Recibo de pago', observations: 'Pago IVA', debit: 45000, credit: 45000 },
    ] });
    const names = () => state.visibleExclusions.value.map((d) => d.name);
    state.exclusionFilter.text = 'SALDO A FAVOR';
    assert.deepEqual(names(), ['CC-6-1']);
    state.exclusionFilter.text = 'recibo de pago';
    assert.deepEqual(names(), ['RP-1-2']);
    state.exclusionFilter.text = '15.532,41';
    assert.deepEqual(names(), ['CC-6-1']);
    state.exclusionFilter.text = '';
    state.exclusionFilter.from = '2026-03-01';
    state.exclusionFilter.to = '2026-03-15';
    assert.deepEqual(names(), ['RP-1-2']);
});

test('opening exclusions copies the current period each time', () => {
    const state = setup();
    state.openExclusions();
    assert.equal(state.exclusionsOpen.value, true);
    assert.equal(state.exclusionFilter.from, '2026-03-01');
    assert.equal(state.exclusionFilter.to, '2026-03-31');

    state.exclusionsOpen.value = false;
    state.exclusionFilter.from = '2025-01-01';
    state.period.desde = '2026-04-01';
    state.period.hasta = '2026-04-30';
    state.openExclusions();
    assert.equal(state.exclusionFilter.from, '2026-04-01');
    assert.equal(state.exclusionFilter.to, '2026-04-30');
});
