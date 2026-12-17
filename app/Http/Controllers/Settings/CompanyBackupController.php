<?php

namespace App\Http\Controllers\Settings;

use App\Jobs\BuildCompanyBackup;
use App\Jobs\RestoreCompanyBackup;
use App\Models\Backup;
use App\Models\Company;
use App\Models\User;
use App\Services\Backup\BackupImporter;
use App\Services\Backup\CompanyBackupImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompanyBackupController extends BackupController
{
    public function index(Request $request): Response
    {
        $this->authorizeCompanyAdmin($request);
        $companyId = $this->companyFor($request)->id;
        $companyUserIds = User::query()->select('id')->where('company_id', $companyId);

        return Inertia::render('Settings/Backups', [
            'backups' => Backup::query()->whereIn('user_id', $companyUserIds)->latest('id')->limit(30)->get()->map(fn (Backup $b) => [
                'id' => $b->id, 'kind' => $b->kind, 'status' => $b->status, 'label' => $b->label, 'size' => $b->size, 'summary' => $b->summary,
                'message' => $b->message, 'user' => $b->user_name, 'created_at' => $b->created_at->format('d/m/Y H:i'),
                'downloadable' => $b->kind === 'respaldo' && $b->status === 'listo' && $b->path,
            ]),
            'busy' => Backup::query()->whereIn('user_id', $companyUserIds)->whereIn('status', ['pendiente', 'procesando'])->exists(),
            'retentionDays' => config('backup.retention_days'),
            'maxUpload' => $this->companyMaxUploadMb(),
            'canRestore' => $this->canRestore(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeCompanyAdmin($request);
        $company = $this->companyFor($request);
        $companyId = $company->id;
        $data = $request->validate(['password' => ['required', 'string', 'min:8', 'confirmed']], [], ['password' => 'contraseña del respaldo']);
        $this->ensureCompanyIdle($companyId);
        $backup = Backup::query()->create([
            'kind' => 'respaldo', 'label' => 'Manual de '.$company->business_name,
            'user_id' => $request->user()->id, 'user_name' => $request->user()->name,
        ]);
        $this->queue(new BuildCompanyBackup($backup->id, $data['password'], $companyId));

        return back()->with('success', 'Estamos generando tu respaldo. Puedes seguir trabajando; aparecerá aquí para descargar.');
    }

    public function download(Request $request, Backup $backup): StreamedResponse
    {
        $this->authorizeCompanyAdmin($request);
        $company = $this->companyFor($request);
        abort_unless($this->belongsToCompany($backup, $company->id), 404);
        abort_unless($backup->kind === 'respaldo' && $backup->status === 'listo' && $backup->path, 404);

        $companyName = trim((string) $company->trade_name);
        if ($companyName === '') {
            $companyName = $company->person_type === 'natural'
                ? trim(implode(' ', array_filter([$company->first_name, $company->last_name])))
                : trim((string) $company->business_name);
        }
        $companyName = $companyName !== '' ? $companyName : 'empresa-'.$company->id;
        $filename = (Str::slug($companyName) ?: 'empresa-'.$company->id)
            .'-respaldo-'.$backup->created_at->format('Ymd-His').'-'.$backup->id.'.zip';

        return Storage::disk(config('backup.disk'))->download($backup->path, $filename);
    }

    public function restore(Request $request, BackupImporter $importer): RedirectResponse
    {
        $this->authorizeCompanyAdmin($request);
        $company = $this->companyFor($request);
        if (! $importer instanceof CompanyBackupImporter) {
            throw new \LogicException('El importador de respaldos por compañía no está registrado.');
        }
        abort_unless($this->canRestore(), 403, 'No puedes restaurar respaldos en este momento.');
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.($this->companyMaxUploadMb() * 1024)],
            'password' => ['required', 'string'],
            'my_password' => ['required', 'string'],
            'confirm' => ['required', 'in:RESTAURAR'],
        ], ['confirm.in' => 'Escribe RESTAURAR para confirmar.'], ['file' => 'archivo', 'password' => 'contraseña del respaldo', 'my_password' => 'tu contraseña']);
        if (! Hash::check($data['my_password'], $request->user()->password)) {
            throw ValidationException::withMessages(['my_password' => 'Tu contraseña no es correcta.']);
        }
        $this->ensureCompanyIdle($company->id);
        $disk = Storage::disk(config('backup.disk'));
        $path = $request->file('file')->storeAs('imports', 'restaurar-'.now()->format('YmdHis').'.zip', config('backup.disk'));
        try {
            $manifest = $importer->inspectForCompany($disk->path($path), $data['password'], $company);
        } catch (\RuntimeException $e) {
            $disk->delete($path);
            throw ValidationException::withMessages(['password' => $e->getMessage()]);
        }
        $backup = Backup::query()->create([
            'kind' => 'restaurar', 'label' => 'Respaldo de '.($manifest['company']['name'] ?? '?').' del '.substr((string) ($manifest['created_at'] ?? ''), 0, 10),
            'path' => $path, 'user_id' => $request->user()->id, 'user_name' => $request->user()->name,
        ]);
        $this->queue(new RestoreCompanyBackup(
            $backup->id,
            $data['password'],
            $company->id,
            $request->user()->id,
            $data['my_password'],
        ));

        return back()->with('success', 'Restaurando el respaldo. Antes guardamos una copia automática de lo que tienes ahora. Al terminar tendrás que volver a ingresar.');
    }

    public function destroy(Request $request, Backup $backup): RedirectResponse
    {
        $this->authorizeCompanyAdmin($request);
        abort_unless($this->belongsToCompany($backup, $this->companyFor($request)->id), 404);
        abort_if(in_array($backup->status, ['pendiente', 'procesando'], true), 422);
        if ($backup->path) {
            Storage::disk(config('backup.disk'))->delete($backup->path);
        }
        $backup->delete();

        return back()->with('success', 'Respaldo eliminado.');
    }

    private function authorizeCompanyAdmin(Request $request): void
    {
        abort_unless($request->user()->hasRole('Administrador'), 403, 'Solo un administrador puede manejar las copias de seguridad.');
    }

    private function companyFor(Request $request): Company
    {
        $company = $request->user()->company;
        abort_unless($company, 403, 'Tu usuario no está asociado a una empresa.');

        return $company;
    }

    private function belongsToCompany(Backup $backup, int $companyId): bool
    {
        return User::query()->whereKey($backup->user_id)->where('company_id', $companyId)->exists();
    }

    private function ensureCompanyIdle(int $companyId): void
    {
        $companyUserIds = User::query()->select('id')->where('company_id', $companyId);
        Backup::query()->whereIn('user_id', $companyUserIds)->whereIn('status', ['pendiente', 'procesando'])
            ->where('updated_at', '<', now()->subHours(2))->update(['status' => 'error', 'message' => 'Se interrumpió.']);
        if (Backup::query()->whereIn('user_id', $companyUserIds)->whereIn('status', ['pendiente', 'procesando'])->exists()) {
            throw ValidationException::withMessages(['password' => 'Ya hay un respaldo o una restauración en curso. Espera a que termine.']);
        }
    }

    private function companyMaxUploadMb(): int
    {
        $toMb = function (string $value): int {
            $number = (int) $value;

            return match (strtolower(substr(trim($value), -1))) {
                'g' => $number * 1024, 'k' => intdiv($number, 1024), 'm' => $number, default => intdiv($number, 1048576),
            };
        };

        return max(1, min($toMb((string) ini_get('upload_max_filesize')), $toMb((string) ini_get('post_max_size'))));
    }
}
