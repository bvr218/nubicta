<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PageHeader from '../../../Components/PageHeader.vue';
import Field from '../../../Components/Field.vue';
import { confirmDialog } from '../../../composables/dialog';

const props = defineProps({
    user: { type: Object, default: null },
    roles: { type: Array, required: true },
    accountant: { type: Boolean, default: false },
    identityMessage: { type: String, default: null },
});

const form = useForm({
    name: props.user?.name ?? '',
    identification: props.user?.identification ?? '',
    email: props.user?.email ?? '',
    phone: props.user?.phone ?? '',
    is_seller: props.user?.is_seller ?? false,
    active: props.user?.active ?? true,
    siigo_id: props.user?.siigo_id ?? '',
    password: '',
    confirm_existing: false,
    roles: props.user?.roles ?? (props.accountant && props.roles.includes('Contador') ? ['Contador'] : []),
});

// Agregar: si el correo ya existe en nubicta solo se le da acceso a esta empresa (no se piden ni cambian sus datos).
const existing = ref(null);
let lookupSeq = 0;
async function lookup() {
    if (props.user) return;
    const email = form.email.trim();
    const seq = ++lookupSeq;
    form.confirm_existing = false;
    if (!email.includes('@')) {
        existing.value = null;
        return;
    }
    const res = await fetch(`/configuracion/usuarios/buscar?${new URLSearchParams({ email })}`, { headers: { Accept: 'application/json' } });
    if (seq === lookupSeq && res.ok) existing.value = await res.json();
}

const identityLocked = computed(() => (props.user ? !props.user.can_edit_identity : !!existing.value?.exists));
const title = computed(() => (props.user ? 'Editar usuario' : props.accountant ? 'Invita a tu contador' : 'Agregar usuario'));

function submit() {
    if (props.user) form.put(`/configuracion/usuarios/${props.user.id}`);
    else form.post('/configuracion/usuarios');
}

async function removeFromCompany() {
    if (!(await confirmDialog(`¿Quitar a ${props.user.name} de esta empresa?\nNo se borra: conserva su historial y su acceso a otras empresas.`))) return;
    router.delete(`/configuracion/usuarios/${props.user.id}`);
}
</script>

<template>
    <Head :title="title" />
    <PageHeader :title="title" back="/configuracion/usuarios">
        <template #actions>
            <button v-if="user && user.active && !user.is_me" type="button" class="s-btn s-btn-outline" @click="removeFromCompany">Quitar de la empresa</button>
            <Link href="/configuracion/usuarios" class="s-btn s-btn-outline">Cancelar</Link>
            <button type="button" class="s-btn s-btn-primary" :disabled="form.processing" @click="submit">Guardar</button>
        </template>
    </PageHeader>

    <form class="s-card mt-[18px] max-w-[900px] p-[22px]" @submit.prevent="submit">
        <div v-if="!user" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Correo electrónico" required :error="form.errors.email">
                <input v-model="form.email" type="email" class="s-input" @blur="lookup" @keydown.enter.prevent="lookup" />
            </Field>
            <p v-if="existing?.exists && existing.member" class="self-end pb-2 text-danger">{{ existing.name }} ya tiene acceso a esta empresa.</p>
            <p v-else-if="existing?.exists" class="self-end pb-2 text-muted">
                <strong class="text-ink">{{ existing.name }}</strong> ya usa nubicta. Se le dará acceso a esta empresa con el perfil que elijas; sus datos y su contraseña no cambian.
            </p>
            <div v-if="existing?.exists && !existing.member && existing.warning" class="rounded-[6px] border border-line bg-[#fff8e6] px-3 py-2 sm:col-span-2">
                <p class="font-semibold text-ink">{{ existing.warning }}</p>
                <label class="mt-2 flex items-center gap-2">
                    <input v-model="form.confirm_existing" type="checkbox" class="accent-primary" /> Sí, estoy seguro de que esta cuenta es de esa persona
                </label>
                <p v-if="form.errors.confirm_existing" class="s-error">{{ form.errors.confirm_existing }}</p>
            </div>
        </div>

        <template v-if="user || !existing?.exists">
            <p v-if="user && identityLocked && identityMessage" class="mb-4 rounded-[6px] border border-line bg-[#f5f9fc] px-3 py-2 text-muted">{{ identityMessage }}</p>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2" :class="{ 'mt-4': !user }">
                <Field label="Nombre completo" required :error="form.errors.name"><input v-model="form.name" class="s-input" :disabled="identityLocked" /></Field>
                <Field label="Identificación" :error="form.errors.identification"><input v-model="form.identification" class="s-input" :disabled="identityLocked" /></Field>
                <Field v-if="user" label="Correo electrónico" required :error="form.errors.email">
                    <input v-model="form.email" type="email" class="s-input" :disabled="identityLocked" />
                </Field>
                <Field label="Teléfono" :error="form.errors.phone"><input v-model="form.phone" class="s-input" :disabled="identityLocked" /></Field>
                <Field v-if="!identityLocked" :label="user ? 'Nueva contraseña (opcional)' : 'Contraseña'" :required="!user" :error="form.errors.password">
                    <input v-model="form.password" type="password" autocomplete="new-password" class="s-input" />
                </Field>
            </div>
        </template>

        <h3 class="mt-6 mb-3 font-bold text-ink">En esta empresa</h3>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Código Siigo" :error="form.errors.siigo_id"><input v-model="form.siigo_id" class="s-input" /></Field>
            <div class="flex items-end gap-6 pb-2">
                <label class="flex items-center gap-2"><input v-model="form.is_seller" type="checkbox" class="accent-primary" /> Es vendedor</label>
                <label v-if="user && !user.is_me" class="flex items-center gap-2"><input v-model="form.active" type="checkbox" class="accent-primary" /> Activo</label>
            </div>
        </div>
        <p v-if="form.errors.active" class="s-error">{{ form.errors.active }}</p>
        <p v-if="form.errors.user" class="s-error">{{ form.errors.user }}</p>

        <div class="mt-6">
            <span class="s-label">Perfil<span class="req">*</span></span>
            <div class="flex flex-wrap gap-3">
                <label v-for="r in roles" :key="r" class="flex cursor-pointer items-center gap-2 rounded-[6px] border px-3 py-2"
                    :class="form.roles.includes(r) ? 'border-primary bg-primary-light' : 'border-line'">
                    <input v-model="form.roles" type="checkbox" :value="r" class="accent-primary" /> {{ r }}
                </label>
            </div>
            <p v-if="form.errors.roles" class="s-error">{{ form.errors.roles }}</p>
        </div>
    </form>
</template>
