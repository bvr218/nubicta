<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import PageHeader from '../../Components/PageHeader.vue';
import Field from '../../Components/Field.vue';

const props = defineProps({
    profile: { type: Object, required: true },
});

const form = useForm({
    name: props.profile.name ?? '',
    identification: props.profile.identification ?? '',
    phone: props.profile.phone ?? '',
    email: props.profile.email ?? '',
    current_password: '',
    password: '',
    password_confirmation: '',
});

function submit() {
    form.put('/mi-perfil', {
        preserveScroll: true,
        onSuccess: () => form.reset('current_password', 'password', 'password_confirmation'),
    });
}
</script>

<template>
    <Head title="Mi perfil" />
    <PageHeader title="Mi perfil" back="/">
        <template #actions>
            <button type="button" class="s-btn s-btn-primary" :disabled="form.processing" @click="submit">Guardar</button>
        </template>
    </PageHeader>

    <form class="s-card mt-[18px] max-w-[900px] p-[22px]" @submit.prevent="submit">
        <p class="mb-4 text-muted">Estos datos son los mismos en todas las empresas en las que trabajas.</p>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Nombre completo" required :error="form.errors.name"><input v-model="form.name" class="s-input" autocomplete="name" /></Field>
            <Field label="Identificación" :error="form.errors.identification"><input v-model="form.identification" class="s-input" /></Field>
            <Field label="Correo electrónico" required :error="form.errors.email"><input v-model="form.email" type="email" class="s-input" autocomplete="email" /></Field>
            <Field label="Teléfono" :error="form.errors.phone"><input v-model="form.phone" class="s-input" autocomplete="tel" /></Field>
        </div>

        <h3 class="mt-6 mb-1 font-bold text-ink">Cambiar contraseña</h3>
        <p class="mb-3 text-muted">Para cambiar tu correo o tu contraseña escribe tu contraseña actual. Deja la nueva en blanco si no la quieres cambiar.</p>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <Field label="Contraseña actual" :error="form.errors.current_password">
                <input v-model="form.current_password" type="password" autocomplete="current-password" class="s-input" />
            </Field>
            <Field label="Contraseña nueva" :error="form.errors.password">
                <input v-model="form.password" type="password" autocomplete="new-password" class="s-input" />
            </Field>
            <Field label="Repite la contraseña nueva" :error="form.errors.password_confirmation">
                <input v-model="form.password_confirmation" type="password" autocomplete="new-password" class="s-input" />
            </Field>
        </div>
    </form>
</template>
