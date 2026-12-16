<?php

namespace App\Support\Multiempresa;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Pasa datos de antes de multiempresa (users.company_id, roles sin equipo, asignaciones sin team_id) al modelo por
 * empresa. Lo usan la migración de multiempresa y la restauración de un respaldo viejo, con el mismo resultado:
 *
 * - Cada rol en uso se copia a cada empresa que lo usa, con sus permisos, y las asignaciones pasan a la copia con
 *   team_id = users.company_id. El rol original queda como plantilla (team_id null), igual los roles sin uso.
 * - Cada copia guarda en roles.template_id la plantilla de la que salió.
 * - Los permisos directos quedan en el equipo de la empresa del usuario.
 * - Cada usuario con empresa queda con su membresía en ella (active, is_seller, siigo_id de users).
 *
 * Supone que las columnas de equipo ya existen. Solo usa el constructor de consultas, en una transacción, y se puede
 * volver a correr: los roles ya copiados no se vuelven a copiar y las membresías que ya existen se dejan como están.
 */
final class LegacyMembershipUpgrade
{
    private const TEAM = 'team_id';

    public static function run(): void
    {
        DB::transaction(function () {
            self::copyRolesPerCompany();
            self::linkCopiesToTemplates();
            self::scopeDirectPermissions();
            self::createMemberships();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private static function copyRolesPerCompany(): void
    {
        $morph = (new User)->getMorphClass();

        $uses = DB::table('model_has_roles as mhr')
            ->join('users as u', 'u.id', '=', 'mhr.model_id')
            ->join('roles as r', 'r.id', '=', 'mhr.role_id')
            ->where('mhr.model_type', $morph)
            ->whereNotNull('u.company_id')
            ->whereNull('r.'.self::TEAM)
            ->select('r.id as role_id', 'r.name', 'r.guard_name', 'u.company_id')
            ->distinct()
            ->get();

        foreach ($uses as $use) {
            $copyId = Teams::copyRole((int) $use->role_id, (int) $use->company_id);

            DB::table('model_has_roles')
                ->where('role_id', $use->role_id)
                ->where('model_type', $morph)
                ->whereIn('model_id', DB::table('users')->where('company_id', $use->company_id)->select('id'))
                ->update(['role_id' => $copyId, self::TEAM => $use->company_id]);
        }
    }

    /** Copias que ya existían sin origen (base con equipos desde antes): su plantilla es la del mismo nombre. */
    private static function linkCopiesToTemplates(): void
    {
        $copies = DB::table('roles')->whereNotNull(self::TEAM)->whereNull(Teams::TEMPLATE)->get(['id', 'name', 'guard_name']);
        foreach ($copies as $copy) {
            $templateId = DB::table('roles')->whereNull(self::TEAM)->where(['name' => $copy->name, 'guard_name' => $copy->guard_name])->value('id');
            if ($templateId) {
                DB::table('roles')->where('id', $copy->id)->update([Teams::TEMPLATE => $templateId]);
            }
        }
    }

    private static function scopeDirectPermissions(): void
    {
        $morph = (new User)->getMorphClass();

        DB::table('model_has_permissions')
            ->where('model_type', $morph)
            ->whereIn('model_id', DB::table('users')->whereNotNull('company_id')->select('id'))
            ->update([self::TEAM => DB::raw('(select company_id from users where users.id = model_has_permissions.model_id)')]);
    }

    private static function createMemberships(): void
    {
        $now = now();
        DB::table('company_user')->insertUsing(
            ['company_id', 'user_id', 'active', 'is_seller', 'siigo_id', 'created_at', 'updated_at'],
            DB::table('users')->whereNotNull('company_id')
                ->whereNotExists(fn ($q) => $q->from('company_user')
                    ->whereColumn('company_user.user_id', 'users.id')
                    ->whereColumn('company_user.company_id', 'users.company_id'))
                ->select('company_id', 'id', 'active', 'is_seller', 'siigo_id', DB::raw('? as created_at'), DB::raw('? as updated_at'))
                ->addBinding([$now, $now], 'select')
        );
    }
}
