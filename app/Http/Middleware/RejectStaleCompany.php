<?php

namespace App\Http\Middleware;

use App\Support\CurrentCompany;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pestaña vieja: la página envía en `X-Empresa` la empresa con la que se abrió. Si al guardar la sesión ya está en
 * otra empresa (se cambió en otra pestaña), se rechaza para no grabar en la empresa equivocada.
 * Sin cabecera pasa (API, enlaces firmados, pruebas). Las lecturas nunca se bloquean.
 */
class RejectStaleCompany
{
    public const MESSAGE = 'Cambiaste de empresa en otra pestaña. Recarga la página antes de guardar.';

    public const HEADER = 'X-Empresa';

    /** Rutas que deben funcionar aunque la pestaña tenga otra empresa. */
    private const EXCEPT = ['empresa-activa', 'logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $sent = $request->header(self::HEADER);
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true) || $sent === null || $sent === ''
            || $request->is(...self::EXCEPT) || $request->user() === null) {
            return $next($request);
        }

        $active = CurrentCompany::id();
        if ($active !== null && (string) $active !== trim((string) $sent)) {
            if ($request->expectsJson() || $request->header('X-Inertia')) {
                return response()->json(['message' => self::MESSAGE], 409);
            }

            return response(self::MESSAGE, 409);
        }

        return $next($request);
    }
}
