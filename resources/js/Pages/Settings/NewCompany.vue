<script setup>
import { computed, ref, watch } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import PageHeader from '../../Components/PageHeader.vue';
import Field from '../../Components/Field.vue';
import { verificationDigit } from '../../colombianNit';

defineProps({
    departments: { type: Array, required: true },
});

const form = useForm({
    person_type: 'juridica',
    nit: '',
    name: '',
    municipality_code: '',
    vat_responsible: true,
    email: '',
});

const department = ref('');
const towns = ref([]);
const dv = computed(() => verificationDigit(form.nit));

watch(department, async (dep) => {
    form.municipality_code = '';
    towns.value = [];
    if (!dep) return;
    const res = await fetch(`/configuracion/municipios/${dep}`, { headers: { Accept: 'application/json' } });
    towns.value = await res.json();
});

function submit() {
    form.post('/empresas');
}
</script>

<template>
    <Head title="Crear empresa" />
    <PageHeader title="Crear empresa" back="/">
        <template #actions>
            <button type="button" class="s-btn s-btn-primary" :disabled="form.processing" @click="submit">Crear empresa</button>
        </template>
    </PageHeader>

    <form class="s-card mt-[18px] max-w-[900px] p-[22px]" @submit.prevent="submit">
        <p class="mb-4 text-muted">
            Con estos datos dejamos la empresa lista para trabajar: plan de cuentas, impuestos, bodega y formas de pago.
            Tú quedas como Administrador. El resto de los datos los completas después en Configuración &gt; Empresa.
        </p>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Tipo de persona" required :error="form.errors.person_type">
                <div class="flex h-[38px] items-center gap-5">
                    <label class="flex items-center gap-2"><input v-model="form.person_type" type="radio" value="juridica" class="accent-primary" /> Empresa</label>
                    <label class="flex items-center gap-2"><input v-model="form.person_type" type="radio" value="natural" class="accent-primary" /> Persona natural</label>
                </div>
            </Field>
            <Field :label="form.person_type === 'natural' ? 'Cédula' : 'NIT'" required :error="form.errors.nit">
                <div class="flex items-center gap-2">
                    <input v-model="form.nit" class="s-input" inputmode="numeric" placeholder="Sin dígito de verificación" />
                    <span v-if="dv" class="whitespace-nowrap text-muted">DV {{ dv }}</span>
                </div>
            </Field>
            <Field :label="form.person_type === 'natural' ? 'Nombre completo' : 'Razón social'" required :error="form.errors.name">
                <input v-model="form.name" class="s-input" />
            </Field>
            <Field label="Correo electrónico" required :error="form.errors.email">
                <input v-model="form.email" type="email" class="s-input" />
            </Field>
            <Field label="Departamento" required>
                <select v-model="department" class="s-input">
                    <option value="">Selecciona</option>
                    <option v-for="d in departments" :key="d.code" :value="d.code">{{ d.name }}</option>
                </select>
            </Field>
            <Field label="Municipio" required :error="form.errors.municipality_code">
                <select v-model="form.municipality_code" class="s-input" :disabled="!department">
                    <option value="">Selecciona</option>
                    <option v-for="m in towns" :key="m.code" :value="m.code">{{ m.name }}</option>
                </select>
            </Field>
            <Field label="Responsable de IVA" required :error="form.errors.vat_responsible">
                <div class="flex h-[38px] items-center gap-5">
                    <label class="flex items-center gap-2"><input v-model="form.vat_responsible" type="radio" :value="true" class="accent-primary" /> Sí</label>
                    <label class="flex items-center gap-2"><input v-model="form.vat_responsible" type="radio" :value="false" class="accent-primary" /> No</label>
                </div>
            </Field>
        </div>
    </form>
</template>
