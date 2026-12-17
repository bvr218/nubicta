<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import PageHeader from '../../../Components/PageHeader.vue';
import Field from '../../../Components/Field.vue';
import { confirmDialog } from '../../../composables/dialog';

const props = defineProps({
    superadmins: { type: Array, required: true },
    initialPassword: { type: String, default: null },
});

const form = useForm({ name: '', email: '' });

function submit() {
    form.post('/configuracion/superadmins', {
        onSuccess: () => form.reset(),
    });
}

async function remove(user) {
    if (await confirmDialog(`¿Quitar el acceso superadmin a ${user.name}?`)) {
        form.delete(`/configuracion/superadmins/${user.id}`);
    }
}
</script>

<template>
    <Head title="Administrar superadmins" />
    <PageHeader title="Administrar superadmins" back="/configuracion" />

    <section class="s-card mt-[18px] max-w-[900px] p-[22px]">
        <p class="mb-5 text-muted">Solo los superadmins pueden ver y administrar esta lista.</p>
        <div v-if="initialPassword" class="mb-5 rounded border border-line bg-[#fff8e6] p-4">
            <p class="font-semibold">Contraseña temporal de la nueva cuenta</p>
            <code class="break-all">{{ initialPassword }}</code>
            <p class="mt-2 text-sm">Guárdala ahora; no se volverá a mostrar.</p>
        </div>

        <form class="mb-7 grid grid-cols-1 items-end gap-4 sm:grid-cols-3" @submit.prevent="submit">
            <Field label="Nombre (solo al crear una cuenta)" :error="form.errors.name">
                <input v-model="form.name" class="s-input" />
            </Field>
            <Field label="Correo electrónico" required :error="form.errors.email">
                <input v-model="form.email" type="email" class="s-input" required />
            </Field>
            <button type="submit" class="s-btn s-btn-primary" :disabled="form.processing">Agregar o habilitar</button>
        </form>

        <p v-if="form.errors.user" class="s-error mb-4">{{ form.errors.user }}</p>
        <div class="s-table-wrap">
            <table class="s-table">
                <thead><tr><th>Nombre</th><th>Correo electrónico</th><th>Acciones</th></tr></thead>
                <tbody>
                    <tr v-for="user in superadmins" :key="user.id">
                        <td>{{ user.name }}</td>
                        <td>{{ user.email }}</td>
                        <td><button type="button" class="text-danger" @click="remove(user)">Quitar superadmin</button></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
</template>
