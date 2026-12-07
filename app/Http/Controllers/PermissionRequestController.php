<?php

namespace App\Http\Controllers;

use App\Services\Permissions\PermissionRequestService;
use App\Support\PermissionExplainer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** "Pedir permiso": registra la solicitud y avisa al administrador. Sin can:, cualquier usuario autenticado puede pedir. */
class PermissionRequestController extends Controller
{
    /** Mensaje humano de un permiso, para el candado del frontend. */
    public function explain(Request $request): JsonResponse
    {
        $permiso = (string) $request->query('permiso');

        return response()->json(PermissionExplainer::explain($request->user(), $permiso ?: null));
    }

    public function store(Request $request, PermissionRequestService $service)
    {
        $data = $request->validate([
            'permission' => ['required', 'string'],
            'url' => ['nullable', 'string'],
        ]);

        $result = $service->request($request->user(), $data['permission'], $data['url'] ?? null);

        if ($request->expectsJson()) {
            return response()->json(['message' => $result['message'], 'created' => $result['created']]);
        }

        return back()->with('success', $result['message']);
    }
}
