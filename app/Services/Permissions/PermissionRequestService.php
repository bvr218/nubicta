<?php

namespace App\Services\Permissions;

use App\Mail\PermissionRequestedMail;
use App\Models\PermissionRequest;
use App\Models\User;
use App\Services\Mail\CompanyMailer;
use App\Support\PermissionExplainer;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/** Guarda la solicitud de permiso y avisa a los administradores de la empresa. */
class PermissionRequestService
{
    /** @return array{created: bool, message: string} */
    public function request(User $user, string $permission, ?string $url): array
    {
        if (! PermissionExplainer::isKnown($permission)) {
            throw ValidationException::withMessages(['permission' => 'Ese permiso no existe.']);
        }

        // Límite: una solicitud pendiente YA AVISADA por (usuario, permiso) cada 24 h.
        // Si el aviso anterior falló (notified_at null) no debe bloquear el reintento: nadie fue avisado.
        $pending = PermissionRequest::query()
            ->where('user_id', $user->id)
            ->where('permission', $permission)
            ->where('status', 'pendiente')
            ->whereNotNull('notified_at')
            ->where('created_at', '>=', now()->subDay())
            ->exists();

        if ($pending) {
            return ['created' => false, 'message' => 'Ya le habíamos avisado al administrador; te avisará cuando lo active.'];
        }

        $row = PermissionRequest::create([
            'company_id' => $user->company_id,
            'user_id' => $user->id,
            'permission' => $permission,
            'url' => $url,
            'status' => 'pendiente',
        ]);

        $this->notify($user, $permission, $url, $row);

        return ['created' => true, 'message' => 'Listo, le avisamos al administrador. Te avisará cuando active el permiso.'];
    }

    private function notify(User $user, string $permission, ?string $url, PermissionRequest $row): void
    {
        try {
            $info = PermissionExplainer::explain($user, $permission);
            $admins = User::query()
                ->where('company_id', $user->company_id)
                ->role('Administrador')
                ->whereNotNull('email')
                ->pluck('email')
                ->all();

            if ($admins === []) {
                return; // sin administradores a quién avisar; la solicitud queda registrada
            }

            // Una ruta ("/ventas/...") se vuelve URL absoluta; una etiqueta ("la API") se muestra tal cual.
            $screen = null;
            if (filled($url)) {
                $screen = (str_starts_with($url, '/') || str_contains($url, '://')) ? URL::to($url) : $url;
            }

            [$fromEmail, $fromName] = CompanyMailer::from($user->company_id);
            $mail = new PermissionRequestedMail(
                requesterName: $user->name,
                actionLabel: mb_strtolower((string) $info['action_label']),
                moduleLabel: (string) $info['module_label'],
                screenUrl: $screen,
                roleEditUrl: $info['role_edit_url'] ? URL::to($info['role_edit_url']) : null,
                fromEmail: $fromEmail,
                fromName: $fromName,
            );

            $mailer = CompanyMailer::configured($user->company_id)
                ? CompanyMailer::mailer($user->company_id)
                : Mail::mailer();
            $mailer->to($admins)->send($mail);

            $row->update(['notified_at' => now()]);
        } catch (\Throwable $e) {
            report($e); // el correo falló, pero la solicitud ya quedó registrada
        }
    }
}
