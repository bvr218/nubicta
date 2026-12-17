<?php

namespace App\Support;

use App\Models\User;
use App\Support\Multiempresa\Teams;

/**
 * Arma, en un solo lugar, el mensaje humano de cualquier permiso negado.
 * Igual para la web y la API. Se apoya en el catálogo config('erp.permissions').
 */
class PermissionExplainer
{
    /**
     * @return array{permission:?string, module_label:?string, action_label:?string, role:?string, admins:list<array{id:int,name:string}>, message:string, requestable:bool, role_edit_url:?string}
     */
    public static function explain(?User $user, ?string $permission): array
    {
        $known = $permission !== null && self::isKnown($permission);
        [$module, $action] = $known ? explode('.', $permission, 2) : [null, null];

        $moduleLabel = $module ? (config("erp.permissions.$module.label") ?? $module) : null;
        $actionLabel = $action ? (config("erp.action_labels.$action") ?? $action) : null;

        $role = $user?->getRoleNames()->first();
        $admins = self::admins($user);
        $requestable = $known && $user !== null;

        $firstRole = $user?->roles->first();
        $roleEditUrl = $firstRole ? "/configuracion/perfiles/{$firstRole->id}/editar" : null;

        if (! $known) {
            $message = 'No tienes permiso para hacer esto. Pídeselo al administrador de la empresa.';
        } else {
            $actionText = mb_strtolower((string) $actionLabel);
            $who = self::joinAdmins($admins);
            $pedir = $who === null
                ? 'Pídeselo al administrador de la empresa.'
                : "Pídeselo a {$who} (administrador).";
            $message = "No puedes {$actionText} en {$moduleLabel}: tu perfil «{$role}» no tiene ese permiso. {$pedir}";
        }

        return [
            'permission' => $known ? $permission : null,
            'module_label' => $moduleLabel,
            'action_label' => $actionLabel,
            'role' => $role,
            'admins' => $admins,
            'message' => $message,
            'requestable' => $requestable,
            'role_edit_url' => $roleEditUrl,
        ];
    }

    /** El permiso existe en el catálogo como "modulo.accion". */
    public static function isKnown(string $permission): bool
    {
        if (! str_contains($permission, '.')) {
            return false;
        }
        [$module, $action] = explode('.', $permission, 2);
        $actions = config("erp.permissions.$module.actions");

        return is_array($actions) && in_array($action, $actions, true);
    }

    /** Administradores de la empresa activa del usuario (miembros activos con ese perfil en esa empresa). */
    private static function admins(?User $user): array
    {
        $companyId = $user ? CurrentCompany::forUser($user) : null;
        if ($companyId === null) {
            return [];
        }

        return Teams::using($companyId, fn () => User::query()
            ->inCompany($companyId)
            ->role('Administrador')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])
            ->all());
    }

    /** Une los nombres con ", " y la última con " o ". Null si no hay. */
    private static function joinAdmins(array $admins): ?string
    {
        $names = array_values(array_filter(array_column($admins, 'name')));
        if ($names === []) {
            return null;
        }
        if (count($names) === 1) {
            return $names[0];
        }
        $last = array_pop($names);

        return implode(', ', $names).' o '.$last;
    }
}
