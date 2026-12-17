<?php

namespace App\Support\Multiempresa;

use App\Models\User;

/**
 * Datos de la persona (nombre, cédula, teléfono, correo, contraseña) son uno solo para todas sus empresas.
 * Otro usuario solo puede cambiarlos si administra usuarios en TODAS las empresas donde esa persona tiene
 * membresía, activa o no; si no, un administrador de una empresa podría quedarse con el acceso de la persona a otra
 * (también a una donde hoy está inactiva: al reactivarla, quien le cambió la clave la conocería).
 */
final class IdentityGuard
{
    public const MESSAGE = 'Esta persona también trabaja en otras empresas; sus datos los cambia ella desde Mi perfil.';

    /** Permiso de Configuración > Usuarios; el perfil Administrador lo tiene siempre (Gate::before). */
    public const PERMISSION = 'configuracion.usuarios';

    public static function canEditIdentity(User $admin, User $target): bool
    {
        if ($admin->is($target)) {
            return true;
        }
        if ($admin->isSuperadmin()) {
            return true;
        }

        $companyIds = $target->memberships()->pluck('company_id')->map(fn ($id) => (int) $id)->all();
        if ($companyIds === []) {
            return false;
        }

        foreach ($companyIds as $companyId) {
            if (! self::managesUsersIn($admin, $companyId)) {
                return false;
            }
        }

        return true;
    }

    private static function managesUsersIn(User $admin, int $companyId): bool
    {
        if (! $admin->belongsToCompany($companyId)) {
            return false;
        }

        return Teams::forUserIn($admin, $companyId,
            fn (User $u) => $u->hasRole('Administrador') || $u->checkPermissionTo(self::PERMISSION));
    }
}
