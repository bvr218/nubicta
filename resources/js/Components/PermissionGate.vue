<script setup>
import { computed } from 'vue';
import { usePermissions } from '../composables/usePermissions';

/*
 * Pone candado a una acción que el usuario no puede hacer, en vez de ocultarla.
 * Si tiene el permiso, muestra el contenido normal. Si no, lo deshabilita
 * (opacidad + candado) y al hacer clic abre el aviso "Pedir permiso".
 */
const props = defineProps({
    perm: { type: String, required: true },
});

const { can, requestPermission } = usePermissions();
const allowed = computed(() => can(props.perm));

// Clic o clic con rueda/ctrl (abrir en pestaña): se cancela la navegación y se abre el aviso.
function blocked(e) {
    e.preventDefault();
    e.stopPropagation();
    requestPermission(props.perm);
}

// Teclado: el candado es enfocable y se activa con Enter o Espacio.
function trigger() {
    requestPermission(props.perm);
}
</script>

<template>
    <slot v-if="allowed" />
    <span
        v-else
        class="relative inline-flex cursor-not-allowed items-center opacity-60"
        role="button"
        tabindex="0"
        :aria-disabled="true"
        title="No tienes permiso para esta acción"
        @click.capture="blocked"
        @auxclick.capture="blocked"
        @keydown.enter.prevent="trigger"
        @keydown.space.prevent="trigger"
    >
        <!-- inert + aria-hidden: el contenido interno no es enfocable ni activable (ni abrir en pestaña nueva). -->
        <span class="pointer-events-none" aria-hidden="true" tabindex="-1" inert><slot /></span>
        <Icon icon="lock" class="ml-[6px] text-[11px] text-muted" />
    </span>
</template>
