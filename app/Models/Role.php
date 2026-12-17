<?php

namespace App\Models;

use Spatie\Permission\Contracts\Role as RoleContract;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;

/**
 * Rol por empresa (team_id = empresa; null = plantilla visible en todas).
 * Si un nombre existe como plantilla y como copia de la empresa, buscar por nombre devuelve la copia.
 */
class Role extends SpatieRole
{
    protected static function findByParam(array $params = []): ?RoleContract
    {
        $registrar = app(PermissionRegistrar::class);

        if (! $registrar->teams) {
            return parent::findByParam($params);
        }

        $teamsKey = $registrar->teamsKey;
        $query = static::query();

        if (array_key_exists($teamsKey, $params)) {
            // Equipo explícito (Role::create con team_id): solo ese equipo, para poder copiar una plantilla a una empresa.
            $query->where($teamsKey, $params[$teamsKey]);
        } else {
            $query->where(fn ($q) => $q->whereNull($teamsKey)->orWhere($teamsKey, getPermissionsTeamId()))
                ->orderByRaw($teamsKey.' is null');
        }
        unset($params[$teamsKey]);

        foreach ($params as $key => $value) {
            $query->where($key, $value);
        }

        return $query->first();
    }
}
