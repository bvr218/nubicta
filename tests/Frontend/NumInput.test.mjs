import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { compileScript, parse } from '@vue/compiler-sfc';
import { createRenderer, h, nextTick, ref } from 'vue';

test('preserves decimal and negative input while updating the numeric value', async () => {
    const source = await readFile('resources/js/Components/Forms/NumInput.vue', 'utf8');
    const { descriptor } = parse(source);
    const script = compileScript(descriptor, { id: 'test', inlineTemplate: true }).content
        .replace(/from (['"])vue\1/g, `from '${import.meta.resolve('vue')}'`);
    const { default: NumInput } = await import(`data:text/javascript;base64,${Buffer.from(script).toString('base64')}`);
    const renderer = createRenderer({
        createElement: (type) => ({ type, props: {}, children: [] }),
        createText: (text) => ({ text }),
        createComment: (text) => ({ text }),
        setText: (node, text) => { node.text = text; },
        setElementText: (node, text) => { node.text = text; },
        patchProp: (node, key, _, value) => { node.props[key] = value; },
        insert: (node, parent) => { parent.children.push(node); },
        remove: () => {},
        parentNode: () => null,
        nextSibling: () => null,
    });
    const value = ref(0);
    const root = { children: [] };
    renderer.createApp({
        render: () => h(NumInput, {
            modelValue: value.value,
            preserveInput: true,
            'onUpdate:modelValue': (v) => { value.value = v; },
        }),
    }).mount(root);
    const input = root.children[0];
    input.props.onFocus();
    await nextTick();
    for (const raw of ['119.', '119.5', '119.50', '-', '-0.', '-0.5']) {
        input.props.onInput({ target: { value: raw } });
        await nextTick();
        assert.equal(input.props.value, raw);
    }
    assert.equal(value.value, -0.5);
    input.props.onBlur();
    await nextTick();
    assert.equal(input.props.value, '-0.50');
});
