<?php

namespace App\Support;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\PermissionRegistrar;

/**
 * Empresa con la que se trabaja; los superadmins pueden seleccionar cualquiera sin tener membresía.
 *
 * Orden: override (colas, comandos, API, `set`/`using`) → en la web, empresa activa o preferida. Los usuarios
 * normales requieren membresía activa; los superadmins pueden seleccionar cualquier empresa existente.
 */
final class CurrentCompany
{
    public const SESSION_KEY = 'active_company_id';

    private const MEMO = 'current_company.resolved';

    private static ?int $override = null;

    public static function id(): ?int
    {
        if (self::$override !== null) {
            return self::$override;
        }

        $user = Auth::user();
        if (! $user instanceof User) {
            return null;
        }

        // Se llama en cada consulta filtrada por empresa: se resuelve una vez por petición y estado.
        $key = $user->getKey().'|'.self::sessionCompanyId().'|'.$user->company_id;
        $memo = request()->attributes->get(self::MEMO);
        if (is_array($memo) && $memo['key'] === $key) {
            return $memo['id'];
        }

        $id = self::resolveFor($user);
        request()->attributes->set(self::MEMO, ['key' => $key, 'id' => $id]);

        return $id;
    }

    public static function get(): ?Company
    {
        $id = self::id();

        return $id ? Company::find($id) : null;
    }

    /** Ejecuta $fn con la empresa activa fijada y restaura la anterior al terminar. */
    public static function using(int $companyId, callable $fn): mixed
    {
        $previous = self::$override;
        self::$override = $companyId;
        try {
            return $fn();
        } finally {
            self::$override = $previous;
        }
    }

    /** Fija la empresa activa en procesos sin sesion (comandos, colas, importadores). */
    public static function set(?int $companyId): void
    {
        self::$override = $companyId;
    }

    /**
     * Empresa a la que debe entrar el usuario. Para superadmins, cualquier empresa existente está disponible;
     * para los demás, cada opción exige membresía activa.
     */
    public static function resolveFor(User $user): ?int
    {
        if ($user->isSuperadmin()) {
            $available = Company::query()->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
            if ($available === []) {
                return null;
            }

            $session = Auth::id() === $user->getKey() ? self::sessionCompanyId() : null;
            foreach ([$session, $user->company_id] as $candidate) {
                if ($candidate !== null && in_array((int) $candidate, $available, true)) {
                    return (int) $candidate;
                }
            }

            return $available[0];
        }

        $active = $user->memberships()->where('active', true)
            ->orderByRaw('last_used_at is null')->orderByDesc('last_used_at')->orderBy('company_id')
            ->pluck('company_id')->map(fn ($id) => (int) $id)->all();

        if ($active === []) {
            return null;
        }

        $session = Auth::id() === $user->getKey() ? self::sessionCompanyId() : null;
        foreach ([$session, $user->company_id] as $candidate) {
            if ($candidate !== null && in_array((int) $candidate, $active, true)) {
                return (int) $candidate;
            }
        }

        return $active[0];
    }

    /**
     * Empresa con la que trabaja $user ahora mismo, siempre con membresía activa (null si no hay):
     * si es el usuario autenticado, la empresa activa (sesión, o la fijada con `set`/`using` en API y colas);
     * si no, la que le tocaría al entrar (`resolveFor`), nunca una empresa activa que otro proceso dejó fijada.
     */
    public static function forUser(User $user): ?int
    {
        $id = Auth::id() === $user->getKey() ? self::id() : self::resolveFor($user);

        return $id !== null && ($user->isSuperadmin() || $user->belongsToCompany($id)) ? $id : null;
    }

    /**
     * Deja $companyId como empresa activa del usuario: sesión, `users.company_id`, `last_used_at` y equipo de permisos.
     *
     * @throws AuthorizationException si no tiene membresía activa en esa empresa.
     */
    public static function activate(User $user, int $companyId): void
    {
        $membership = $user->memberships()->where('company_id', $companyId)->where('active', true)->first();
        if (! $membership instanceof CompanyUser && ! ($user->isSuperadmin() && Company::query()->whereKey($companyId)->exists())) {
            throw new AuthorizationException('No tienes acceso activo a esa empresa.');
        }

        if (app()->bound('session')) {
            session()->put(self::SESSION_KEY, $companyId);
        }
        if ((int) $user->company_id !== $companyId) {
            $user->forceFill(['company_id' => $companyId])->saveQuietly();
        }
        $membership?->forceFill(['last_used_at' => now()])->saveQuietly();

        self::useTeam($user, $companyId);
    }

    /** Fija el equipo de spatie (= empresa) y olvida los roles ya cargados del usuario, que eran de otro equipo. */
    public static function useTeam(User $user, int $companyId): void
    {
        app(PermissionRegistrar::class)->setPermissionsTeamId($companyId);
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }

    private static function sessionCompanyId(): ?int
    {
        if (! app()->bound('session')) {
            return null;
        }
        $value = session()->get(self::SESSION_KEY);

        return $value === null ? null : (int) $value;
    }
}
