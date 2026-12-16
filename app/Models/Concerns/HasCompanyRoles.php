<?php

namespace App\Models\Concerns;

use App\Support\Multiempresa\Teams;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Spatie\Permission\Contracts\Role as RoleContract;
use Spatie\Permission\Exceptions\RoleDoesNotExist;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Support\Config;
use Spatie\Permission\Traits\HasRoles;

use function Illuminate\Support\enum_value;

/**
 * HasRoles de spatie con equipos = empresas. Si no hay equipo fijado ni empresa activa (consola, colas,
 * pruebas sin sesión), los roles y permisos del usuario se leen, asignan y quitan en su propia empresa
 * (users.company_id) en vez de en un equipo nulo, donde spatie no encontraría nada.
 */
trait HasCompanyRoles
{
    use HasRoles {
        roles as private spatieRoles;
        scopeRole as private spatieScopeRole;
        permissions as private spatiePermissions;
        assignRole as private spatieAssignRole;
        syncRoles as private spatieSyncRoles;
        removeRole as private spatieRemoveRole;
        givePermissionTo as private spatieGivePermissionTo;
        syncPermissions as private spatieSyncPermissions;
        revokePermissionTo as private spatieRevokePermissionTo;
    }

    public function roles(): BelongsToMany
    {
        if (getPermissionsTeamId() !== null) {
            return $this->spatieRoles();
        }

        $pivot = Config::modelHasRolesTable();
        $teamsKey = Config::teamForeignKey();
        $rolesTeam = Config::rolesTable().'.'.$teamsKey;

        // SQL y no $this->company_id: en carga ansiosa y whereHas la relación se arma sobre un modelo vacío.
        return $this->morphToMany(Config::roleModel(), 'model', $pivot, Config::morphKey(), app(PermissionRegistrar::class)->pivotRole)
            ->withPivot($teamsKey)
            ->whereRaw($this->ownCompanySql($pivot))
            ->where(fn ($q) => $q->whereNull($rolesTeam)->orWhereColumn($rolesTeam, "$pivot.$teamsKey"));
    }

    public function permissions(): BelongsToMany
    {
        if (getPermissionsTeamId() !== null) {
            return $this->spatiePermissions();
        }

        $pivot = Config::modelHasPermissionsTable();

        return $this->morphToMany(Config::permissionModel(), 'model', $pivot, Config::morphKey(), app(PermissionRegistrar::class)->pivotPermission)
            ->withPivot(Config::teamForeignKey())
            ->whereRaw($this->ownCompanySql($pivot));
    }

    /**
     * User::role('X') por nombre: spatie lo vuelve un solo id (la plantilla si no hay equipo, que tras la
     * migración nadie tiene). Aquí se filtra por nombre dentro de roles(), que ya limita al equipo (o a la
     * empresa de cada usuario si no hay equipo), así no se cruzan empresas.
     *
     * @param  string|int|array|RoleContract|Collection|BackedEnum  $roles
     */
    public function scopeRole(Builder $query, $roles, ?string $guard = null, bool $without = false): Builder
    {
        $guard = $guard ?: $this->getDefaultGuardName();
        $ids = [];
        $names = [];

        foreach (Arr::wrap($roles instanceof Collection ? $roles->all() : $roles) as $role) {
            $role = $role instanceof RoleContract ? $role : enum_value($role);
            if ($role instanceof RoleContract || is_int($role) || PermissionRegistrar::isUid($role)) {
                $ids[] = $role;

                continue;
            }
            if (! $this->getRoleClass()::query()->where(['name' => $role, 'guard_name' => $guard])->exists()) {
                throw RoleDoesNotExist::named($role, $guard);
            }
            $names[] = $role;
        }

        if ($names === []) {
            return $this->spatieScopeRole($query, $ids, $guard, $without);
        }

        $rolesTable = Config::rolesTable();
        $key = (new ($this->getRoleClass())())->getKeyName();
        $ids = array_map(fn ($r) => $r instanceof RoleContract ? $r->getKey() : $this->getRoleClass()::findById($r, $guard)->getKey(), $ids);

        return $query->{! $without ? 'whereHas' : 'whereDoesntHave'}('roles', fn (Builder $q) => $q->where(fn (Builder $q) => $q
            ->whereIn("$rolesTable.$key", $ids)
            ->orWhere(fn (Builder $q) => $q->whereIn("$rolesTable.name", $names)->where("$rolesTable.guard_name", $guard))
        ));
    }

    public function assignRole(...$roles): static
    {
        return $this->inOwnCompanyTeam(fn () => $this->spatieAssignRole(...$this->companyCopies($roles)));
    }

    public function syncRoles(...$roles): static
    {
        return $this->inOwnCompanyTeam(fn () => $this->spatieSyncRoles(...$this->companyCopies($roles)));
    }

    /**
     * Con equipo, un perfil por nombre o una plantilla se cambia por la copia de la empresa (se crea si falta):
     * el usuario nunca queda con la plantilla, que la empresa no puede editar.
     */
    private function companyCopies(array $roles): array
    {
        $team = getPermissionsTeamId();
        if ($team === null) {
            return $roles;
        }
        $teamsKey = Config::teamForeignKey();

        return collect($roles)->flatten()->map(function ($role) use ($team, $teamsKey) {
            $role = $role instanceof RoleContract ? $role : enum_value($role);
            if (is_string($role) && ! PermissionRegistrar::isUid($role)) {
                return Teams::companyRole($role, (int) $team, $this->getDefaultGuardName()) ?? $role;
            }
            if ($role instanceof RoleContract && $role->getAttribute($teamsKey) === null) {
                return $this->getRoleClass()::query()->find(Teams::copyRole((int) $role->getKey(), (int) $team));
            }

            return $role;
        })->all();
    }

    public function removeRole(...$role): static
    {
        return $this->inOwnCompanyTeam(fn () => $this->spatieRemoveRole(...$role));
    }

    public function givePermissionTo(...$permissions): static
    {
        return $this->inOwnCompanyTeam(fn () => $this->spatieGivePermissionTo(...$permissions));
    }

    public function syncPermissions(...$permissions): static
    {
        return $this->inOwnCompanyTeam(fn () => $this->spatieSyncPermissions(...$permissions));
    }

    public function revokePermissionTo($permission): static
    {
        return $this->inOwnCompanyTeam(fn () => $this->spatieRevokePermissionTo($permission));
    }

    /** El equipo del pivote es la empresa del propio usuario. */
    private function ownCompanySql(string $pivot): string
    {
        $teamsKey = Config::teamForeignKey();
        $morphKey = Config::morphKey();
        $users = $this->getTable();

        return "$pivot.$teamsKey = (select own_company.company_id from $users as own_company where own_company.{$this->getKeyName()} = $pivot.$morphKey)";
    }

    private function inOwnCompanyTeam(callable $fn): mixed
    {
        if (getPermissionsTeamId() !== null || ! $this->company_id) {
            return $fn();
        }

        return Teams::using((int) $this->company_id, $fn);
    }
}
