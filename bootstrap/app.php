<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Support\PermissionExplainer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands()
    ->withMiddleware(function (Middleware $middleware): void {
        // LogoutAfterRestore primero: tras restaurar, el id de la sesión puede ser de otra persona y
        // ResolveActiveCompany escribiría en ese usuario (users.company_id, last_used_at).
        $middleware->web(append: [\App\Http\Middleware\LogoutAfterRestore::class, \App\Http\Middleware\ResolveActiveCompany::class, \App\Http\Middleware\RejectStaleCompany::class, HandleInertiaRequests::class]);
        $middleware->redirectGuestsTo('/login');
        $middleware->redirectUsersTo('/');
        $middleware->trustProxies(at: '*');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Avisos claros de permiso negado (403), iguales en web, Inertia y API.
        $denied = function (Request $request, ?string $permission = null, ?string $message = null) {
            $user = $request->user();
            if ($permission === null && ($route = $request->route())) {
                foreach ($route->gatherMiddleware() as $m) {
                    if (is_string($m) && str_starts_with($m, 'can:')) {
                        $ability = explode(',', substr($m, 4))[0];
                        if (! $user || Gate::forUser($user)->denies($ability)) {
                            $permission = $ability;
                            break;
                        }
                    }
                }
            }
            $data = PermissionExplainer::explain($user, $permission);
            if ($permission === null && $message !== null && $message !== '') {
                // abort(403, 'mensaje propio'): ese mensaje ya explica la negación mejor que el genérico.
                $data['message'] = $message;
            }
            $data['url'] = $request->fullUrl();

            if ($request->header('X-Inertia')) {
                $previous = url()->previous();
                $target = ($previous && $previous !== $request->fullUrl()) ? $previous : '/';

                return redirect($target)->with('permission_denied', $data);
            }
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => $data['message'],
                    'permiso' => $data['permission'],
                    'perfil' => $data['role'],
                    'administradores' => array_column($data['admins'], 'name'),
                    'solicitable' => $data['requestable'],
                ], 403);
            }

            return response()->view('errors.403', ['denied' => $data], 403);
        };

        $exceptions->render(function (AuthorizationException $e, Request $request) use ($denied) {
            // Respeta un status propio distinto de 403 (denyWithStatus/denyAsNotFound): no es un permiso negado.
            if ($e->hasStatus() && $e->status() !== 403) {
                return null;
            }

            return $denied($request);
        });
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($denied) {
            if ($e->getStatusCode() !== 403) {
                return null;
            }

            // La excepción propia de la API (y cualquier 403) ya sabe el permiso cuando aplica.
            return $e instanceof \App\Exceptions\PermissionDenied
                ? $denied($request, $e->permission)
                // Solo el mensaje de abort(403, '...'); los 403 del framework (firma inválida, etc.) vienen en inglés.
                : $denied($request, null, $e::class === \Symfony\Component\HttpKernel\Exception\HttpException::class ? $e->getMessage() : null);
        });

        $exceptions->render(function (QueryException $e, Request $request) {
            if (config('app.debug')) {
                return null;
            }
            $message = 'No se pudo completar la operación. Revisa la configuración de la empresa.';
            if ($request->header('X-Inertia')) {
                return back()->with('error', $message);
            }
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => $message], 500);
            }

            return response($message, 500);
        });
    })->create();
