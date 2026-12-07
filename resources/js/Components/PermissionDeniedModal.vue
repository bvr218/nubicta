<script setup>
import { onMounted, onBeforeUnmount, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';

const page = usePage();
const open = ref(false);
const sending = ref(false);
const data = ref(null); // { permission, message, requestable, url }

function show(payload) {
    data.value = payload;
    open.value = true;
}

function close() {
    open.value = false;
    data.value = null;
}

// 1) Un 403 de Inertia llega como flash.permission_denied.
watch(
    () => page.props.flash?.permission_denied,
    (denied) => {
        if (denied) show(denied);
    },
    { immediate: true, deep: true },
);

// 2) Un candado del frontend dispara el evento; pedimos el mensaje al backend.
async function onDenied(e) {
    const permission = e.detail?.permission;
    if (!permission) return;
    try {
        const res = await fetch(`/permisos/explicar?permiso=${encodeURIComponent(permission)}`, {
            headers: { Accept: 'application/json' },
        });
        const info = await res.json();
        show({ ...info, url: window.location.pathname + window.location.search });
    } catch {
        show({ permission, message: 'No tienes permiso para hacer esto. Pídeselo al administrador de la empresa.', requestable: true, url: window.location.pathname });
    }
}

onMounted(() => window.addEventListener('nubicta:permiso-denegado', onDenied));
onBeforeUnmount(() => window.removeEventListener('nubicta:permiso-denegado', onDenied));

function pedir() {
    if (!data.value?.permission) return;
    sending.value = true;
    router.post(
        '/permisos/solicitar',
        { permission: data.value.permission, url: data.value.url ?? window.location.pathname },
        {
            preserveScroll: true,
            preserveState: true,
            onFinish: () => {
                sending.value = false;
                close();
            },
        },
    );
}
</script>

<template>
    <div v-if="open" class="fixed inset-0 z-[110] flex items-center justify-center bg-black/50 px-4" @keydown.esc="close">
        <div class="w-[360px] max-w-[92vw] rounded-[8px] bg-white px-[24px] pb-[20px] pt-[22px] text-center text-[13px] text-ink shadow-xl" role="dialog" aria-modal="true">
            <span class="mx-auto mb-[12px] flex h-[48px] w-[48px] items-center justify-center rounded-full bg-primary-light text-primary">
                <Icon icon="lock" class="text-[20px]" />
            </span>
            <h2 class="mb-[8px] text-[15px] font-bold">No tienes permiso</h2>
            <p class="mb-[18px] leading-[1.5] text-ink-soft">{{ data?.message }}</p>
            <div class="flex justify-center gap-[8px]">
                <button v-if="data?.requestable" type="button" class="s-btn s-btn-primary px-[16px]" :disabled="sending" @click="pedir">
                    {{ sending ? 'Enviando…' : 'Pedir permiso' }}
                </button>
                <button type="button" class="s-btn s-btn-outline px-[16px]" @click="close">
                    {{ data?.requestable ? 'Cancelar' : 'Entendido' }}
                </button>
            </div>
        </div>
    </div>
</template>
