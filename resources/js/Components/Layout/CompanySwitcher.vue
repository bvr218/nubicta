<script setup>
import { computed, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';

/* Selector de empresa del menú del usuario: lista sus empresas activas, marca la actual y cambia la sesión a otra. */
const emit = defineEmits(['close']);
const page = usePage();
const active = computed(() => page.props.auth?.company);
const companies = computed(() => page.props.auth?.companies ?? []);
const createUrl = computed(() => page.props.auth?.create_company_url);
const switching = ref(null);

function pick(c) {
    if (c.id === active.value?.id || switching.value) return;
    switching.value = c.id;
    router.post('/empresa-activa', { company_id: c.id }, {
        onFinish: () => {
            switching.value = null;
            emit('close');
        },
    });
}
</script>

<template>
    <div v-if="companies.length || createUrl">
        <p class="mb-1 text-[11px] font-bold uppercase text-muted">Empresa</p>
        <ul role="menu" class="-mx-4 max-h-[240px] overflow-y-auto">
            <li v-for="c in companies" :key="c.id" role="menuitem">
                <button type="button" class="flex w-full items-start gap-2 px-4 py-[6px] text-left hover:bg-[#e0f2fe] disabled:opacity-60"
                    :class="c.id === active?.id && 'font-semibold'" :aria-current="c.id === active?.id ? 'true' : undefined" :disabled="switching !== null" @click="pick(c)">
                    <span class="w-[14px] shrink-0 text-primary"><Icon v-if="c.id === active?.id" icon="check" /></span>
                    <span class="min-w-0">
                        <span class="block truncate text-[13px] text-ink">{{ c.name }}</span>
                        <span class="block text-[11px] text-muted">NIT {{ c.nit }}</span>
                    </span>
                </button>
            </li>
        </ul>
        <Link v-if="createUrl" :href="createUrl" class="mt-1 flex items-center gap-2 text-[13px] text-primary hover:underline" @click="emit('close')">
            <Icon icon="plus" class="w-[14px]" /> Crear empresa
        </Link>
    </div>
</template>
