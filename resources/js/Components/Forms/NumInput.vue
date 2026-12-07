<script setup>
import { computed, ref } from 'vue';

/* Campo numerico de Siigo: muestra 0.00 con separador de miles y edita el valor plano al enfocar. */
const props = defineProps({
    modelValue: { type: [Number, String, null], default: 0 },
    decimals: { type: Number, default: 2 },
    plain: { type: Boolean, default: false },
    preserveInput: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue']);
const focused = ref(false);
const draft = ref('');

const shown = computed(() => {
    if (focused.value) return props.preserveInput ? draft.value : (props.modelValue ?? '');
    if (props.plain && (props.modelValue === null || props.modelValue === '')) return '';
    const n = Number(props.modelValue || 0);
    return n.toLocaleString('en-US', { minimumFractionDigits: props.decimals, maximumFractionDigits: Math.max(props.decimals, 6) });
});

function input(e) {
    const raw = e.target.value.replace(/,/g, '');
    if (props.preserveInput) draft.value = raw;
    emit('update:modelValue', raw === '' || raw === '-' ? (props.plain ? null : 0) : Number(raw));
}

function focus() {
    draft.value = String(props.modelValue ?? '');
    focused.value = true;
}
</script>

<template>
    <input :value="shown" inputmode="decimal" :class="plain ? '' : 'doc-input doc-num'" @focus="focus" @blur="focused = false" @input="input" />
</template>
