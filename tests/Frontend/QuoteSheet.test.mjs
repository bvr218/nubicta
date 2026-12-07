import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { compileScript, parse } from '@vue/compiler-sfc';
import { createSSRApp, h } from 'vue';
import { renderToString } from '@vue/server-renderer';

const source = await readFile('resources/js/Components/QuoteSheet.vue', 'utf8');
const { descriptor } = parse(source);
const script = compileScript(descriptor, { id: 'quote-test', inlineTemplate: true }).content
    .replace(/from (['"])vue\1/g, `from '${import.meta.resolve('vue')}'`);
const { default: QuoteSheet } = await import(`data:text/javascript;base64,${Buffer.from(script).toString('base64')}`);

const doc = {
    type: 'CT', name: 'CT-1', status: 'issued', header_text: 'Saludo de prueba', footer_text: 'Condiciones de prueba',
    observations: 'No duplicar', totals: { total: 226.10, discount: 10 },
    tax_lines: [], retentions: [],
    items: [{ description: 'Servicio de prueba', quantity: 2, price: 100.123456, total: 226.10, discount_percent: 5, charge_rate: 19, withholding_percent: 0.6 }],
};
const render = (value) => renderToString(createSSRApp({ render: () => h(QuoteSheet, { doc: value, company: {} }) }));

test('quotation displays separated texts and line values in their intended positions', async () => {
    const html = await render(doc);
    assert.ok(html.indexOf('Saludo de prueba') < html.indexOf('Servicio de prueba'));
    assert.ok(html.indexOf('Servicio de prueba') < html.indexOf('Condiciones de prueba'));
    assert.doesNotMatch(html, /No duplicar/);
    for (const text of ['Valor Unitario', '%Dcto', '%Impuesto', '%Retención', '100.123456', '5 %', '19 %', '0.6 %']) {
        assert.ok(html.includes(text), text);
    }
});

test('remission retains its original columns and observations', async () => {
    const html = await render({ ...doc, type: 'RM' });
    assert.doesNotMatch(html, /Valor Unitario|%Dcto|%Impuesto|%Retención|Saludo de prueba|Condiciones de prueba/);
    assert.match(html, /No duplicar/);
});
