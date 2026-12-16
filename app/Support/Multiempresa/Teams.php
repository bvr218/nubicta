<?php

namespace App\Support\Multiempresa;

use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/** Ayudas para los equipos de spatie, donde cada equipo es una empresa. */
final class Teams
{
    /** Columna de roles con la plantilla de la que salió una copia. */
    public const TEMPLATE = 'template_id';

    /** Ejecuta $fn con roles y permisos de $companyId y restaura el equipo anterior al terminar. */
    public static function using(int $companyId, callable $fn): mixed
    {
        $registrar = app(PermissionRegistrar::class);
        $previous = app(CompanyTeamResolver::class)->explicitTeamId();

        $registrar->setPermissionsTeamId($companyId);
        self::forgetLoadedRoles();
        try {
            return $fn();
        } finally {
            $registrar->setPermissionsTeamId($previous);
            self::forgetLoadedRoles();
        }
    }

    /**
     * Ejecuta $fn($user) con los roles y permisos que $user tiene en $companyId. Los roles ya cargados en el
     * modelo son de otro equipo (empresa): se descartan antes y después.
     */
    public static function forUserIn(User $user, int $companyId, callable $fn): mixed
    {
        return self::using($companyId, function () use ($user, $fn) {
            $user->unsetRelation('roles')->unsetRelation('permissions');
            try {
                return $fn($user);
            } finally {
                $user->unsetRelation('roles')->unsetRelation('permissions');
            }
        });
    }

    /**
     * Administrador (la copia de la empresa) con membresía activa en cada empresa de la instalación. Las copias de
     * seguridad son de toda la instalación, así que solo esta persona puede generarlas o restaurarlas.
     */
    public static function isAdminEverywhere(User $user): bool
    {
        $companyIds = Company::query()->orderBy('id')->pluck('id');
        if ($companyIds->isEmpty()) {
            return false;
        }

        foreach ($companyIds as $companyId) {
            if (! $user->belongsToCompany((int) $companyId)
                || ! self::forUserIn($user, (int) $companyId, fn (User $u) => $u->hasRole('Administrador'))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Copia a la empresa cada rol plantilla (team_id null) que aún no tenga copia, con sus permisos.
     * Las copias que ya existen no se tocan: pueden haber sido editadas en la empresa.
     */
    public static function copyTemplateRoles(int $companyId): void
    {
        $teamKey = app(PermissionRegistrar::class)->teamsKey;

        foreach (DB::table('roles')->whereNull($teamKey)->pluck('id') as $templateId) {
            self::copyRole((int) $templateId, $companyId);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Copia de una plantilla en la empresa. La copia recuerda su origen en roles.template_id, así sigue siendo
     * «la copia» aunque la empresa le cambie el nombre. Si no existe, se crea con los permisos de la plantilla;
     * si la empresa ya tiene un rol con ese nombre sin origen, se adopta como copia. Solo usa el constructor de
     * consultas para servir también en migraciones. Devuelve el id de la copia.
     */
    public static function copyRole(int $templateId, int $companyId): int
    {
        $teamKey = app(PermissionRegistrar::class)->teamsKey;

        $existing = DB::table('roles')->where([$teamKey => $companyId, self::TEMPLATE => $templateId])->value('id');
        if ($existing) {
            return (int) $existing;
        }

        $source = DB::table('roles')->where('id', $templateId)->first(['name', 'guard_name']);
        $sameName = DB::table('roles')->where(['name' => $source->name, 'guard_name' => $source->guard_name, $teamKey => $companyId])->first(['id', self::TEMPLATE]);
        if ($sameName) {
            if ($sameName->{self::TEMPLATE} === null) {
                DB::table('roles')->where('id', $sameName->id)->update([self::TEMPLATE => $templateId]);
            }

            return (int) $sameName->id;
        }

        $copyId = (int) DB::table('roles')->insertGetId([
            $teamKey => $companyId, self::TEMPLATE => $templateId, 'name' => $source->name, 'guard_name' => $source->guard_name,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('role_has_permissions')->insertOrIgnoreUsing(
            ['permission_id', 'role_id'],
            DB::table('role_has_permissions')->where('role_id', $templateId)->select('permission_id', DB::raw($copyId))
        );

        return $copyId;
    }

    /**
     * Rol de la empresa para un nombre: su rol con ese nombre o, si no lo tiene, su copia de la plantilla con ese
     * nombre (creándola si falta; puede tener otro nombre si la empresa la renombró). Null si no existe ninguno.
     * Así a un usuario nunca se le asigna la plantilla misma.
     */
    public static function companyRole(string $name, int $companyId, string $guard = 'web'): ?Role
    {
        $teamKey = app(PermissionRegistrar::class)->teamsKey;
        $own = Role::query()->where([$teamKey => $companyId, 'name' => $name, 'guard_name' => $guard])->first();
        if ($own) {
            return $own;
        }

        $templateId = Role::query()->whereNull($teamKey)->where(['name' => $name, 'guard_name' => $guard])->value('id');
        if (! $templateId) {
            return null;
        }
        $copyId = self::copyRole((int) $templateId, $companyId);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return Role::query()->find($copyId);
    }

    /**
     * Nombres de perfil que se pueden asignar en la empresa: sus roles y las plantillas de las que aún no tiene
     * copia (se copian al asignarlas). Una plantilla ya copiada aparece con el nombre de la copia.
     *
     * @return list<string>
     */
    public static function assignableRoleNames(int $companyId, string $guard = 'web'): array
    {
        $teamKey = app(PermissionRegistrar::class)->teamsKey;
        $copied = Role::query()->where($teamKey, $companyId)->whereNotNull(self::TEMPLATE)->select(self::TEMPLATE);

        return Role::query()->where('guard_name', $guard)
            ->where(fn ($q) => $q->where($teamKey, $companyId)
                ->orWhere(fn ($t) => $t->whereNull($teamKey)->whereNotIn('id', $copied)))
            ->orderBy('name')->pluck('name')->unique()->values()->all();
    }

    /** Los roles/permisos ya cargados del usuario autenticado son de otro equipo: se vuelven a leer. */
    private static function forgetLoadedRoles(): void
    {
        Auth::user()?->unsetRelation('roles')->unsetRelation('permissions');
    }
}
