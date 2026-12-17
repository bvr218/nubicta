<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\CurrentCompany;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resuelve la empresa activa de la sesión (solo con membresía activa) y fija el equipo de permisos.
 * Si el usuario ya no tiene acceso activo a ninguna empresa, cierra la sesión.
 */
class ResolveActiveCompany
{
    public const NO_ACCESS = 'Tu usuario no tiene acceso activo a ninguna empresa.';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! $request->hasSession()) {
            return $next($request);
        }

        $companyId = CurrentCompany::resolveFor($user);
        if ($companyId === null) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            // 303 en PUT/PATCH/DELETE: así Inertia sigue la redirección con GET en vez de repetir el método (405).
            return redirect('/login', $request->isMethod('GET') || $request->isMethod('HEAD') ? 302 : 303)->with('error', self::NO_ACCESS);
        }

        $inSession = $request->session()->get(CurrentCompany::SESSION_KEY);
        if ($inSession !== null && (int) $inSession === $companyId && (int) $user->company_id === $companyId) {
            CurrentCompany::useTeam($user, $companyId);
        } else {
            // Primera petición de la sesión o la empresa guardada dejó de ser válida: se activa la que corresponde.
            CurrentCompany::activate($user, $companyId);
        }

        return $next($request);
    }
}
