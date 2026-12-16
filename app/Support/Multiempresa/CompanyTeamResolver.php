<?php

namespace App\Support\Multiempresa;

use App\Support\CurrentCompany;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Contracts\PermissionsTeamResolver;

/**
 * Equipo de spatie = empresa. Si alguien fijó el equipo (setPermissionsTeamId / Teams::using) manda ese;
 * si no, la empresa activa (CurrentCompany), así los roles y permisos siguen a la empresa sin pasos extra.
 */
class CompanyTeamResolver implements PermissionsTeamResolver
{
    protected int|string|null $teamId = null;

    public function __construct()
    {
        // spatie la crea con `new`; se registra para que Teams::using pueda leer y restaurar el equipo fijado.
        app()->instance(self::class, $this);
    }

    public function setPermissionsTeamId(int|string|Model|null $id): void
    {
        $this->teamId = $id instanceof Model ? $id->getKey() : $id;
    }

    public function getPermissionsTeamId(): int|string|null
    {
        return $this->teamId ?? CurrentCompany::id();
    }

    /** El equipo fijado explícitamente, sin caer a la empresa activa. */
    public function explicitTeamId(): int|string|null
    {
        return $this->teamId;
    }
}
