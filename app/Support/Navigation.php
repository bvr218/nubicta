<?php

namespace App\Support;

use App\Models\User;

final class Navigation
{
    /** @return list<array<string, mixed>> */
    public static function sidebar(?User $user): array
    {
        return array_values(array_filter(
            config('erp.sidebar'),
            fn (array $item) => self::allowed($user, $item['permission'] ?? null),
        ));
    }

    /**
     * Menú "+ Crear": se muestran TODOS los ítems; los que el usuario no puede usar van con candado
     * (allowed = false) en vez de ocultarse, para que sepa que la función existe y pueda pedir el permiso.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function createMenu(?User $user): array
    {
        $menu = [];
        foreach (config('erp.create_menu') as $column => $items) {
            $menu[$column] = array_map(fn (array $i) => [
                'label' => $i['label'],
                'url' => $i['url'],
                'permission' => $i['permission'] ?? null,
                'allowed' => self::allowed($user, $i['permission'] ?? null),
            ], $items);
        }

        return $menu;
    }

    /** @return array<string, list<array<string, mixed>>> */
    public static function configMenu(User $user): array
    {
        $menu = config('config_menu');
        if ($user->isSuperadmin()) {
            $menu['General'][] = [
                'title' => 'Administración global',
                'column' => 1,
                'items' => [['label' => 'Administrar superadmins', 'url' => '/configuracion/superadmins']],
            ];
        }

        return $menu;
    }

    public static function allowed(?User $user, ?string $permission): bool
    {
        if ($permission === null) {
            return true;
        }
        if ($user === null) {
            return false;
        }

        return $user->hasRole('Administrador') || $user->can($permission);
    }
}
