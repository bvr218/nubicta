<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** 403 que sabe qué permiso "modulo.accion" se negó, para que el renderer lo explique. */
class PermissionDenied extends AccessDeniedHttpException
{
    public function __construct(public readonly string $permission, ?string $message = null)
    {
        parent::__construct($message ?? "Permiso requerido: {$permission}.");
    }
}
