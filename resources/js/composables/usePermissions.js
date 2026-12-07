import { usePage } from '@inertiajs/vue3';

/* Permisos del usuario en el frontend. auth.permissions trae ['*'] para el Administrador. */
export function usePermissions() {
    const page = usePage();

    const can = (perm) => {
        const list = page.props.auth?.permissions ?? [];
        return list.includes('*') || list.includes(perm);
    };

    /* Abre el aviso de permiso negado (lo escucha PermissionDeniedModal). */
    const requestPermission = (perm) => {
        window.dispatchEvent(new CustomEvent('nubicta:permiso-denegado', { detail: { permission: perm } }));
    };

    return { can, requestPermission };
}
