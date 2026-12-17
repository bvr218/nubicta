<?php

namespace App\Http\Controllers\Settings;

use App\Jobs\BuildCompanyBackup;
use App\Jobs\RestoreCompanyBackup;
use App\Models\Backup;
use App\Models\Company;
use App\Models\User;
use App\Services\Backup\BackupImporter;
use App\Services\Backup\CompanyBackupImporter;
use App\Support\Multiempresa\Teams;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        $company = $this->companyFor($request);
        $adminCompanies = $this->adminCompanies($request->user());
        $companyIds = $adminCompanies->modelKeys();
        $legacyUserIds = User::query()->select('id')->where('company_id', $company->id);
        $backups = Backup::query()->where(function ($query) use ($companyIds, $legacyUserIds) {
            $query->whereIn('company_id', $companyIds)
                ->orWhere(fn ($legacy) => $legacy->whereNull('company_id')->whereIn('user_id', $legacyUserIds));
        });
        $busyCompanyIds = Backup::query()->whereIn('company_id', $companyIds)->whereIn('status', ['pendiente', 'procesando'])
            ->pluck('company_id')->map(fn ($id) => (int) $id)->all();
        if (Backup::query()->whereNull('company_id')->whereIn('user_id', $legacyUserIds)
            ->whereIn('status', ['pendiente', 'procesando'])->exists()) {
            $busyCompanyIds[] = (int) $company->id;
        }

        return Inertia::render('Settings/Backups', [
            'backups' => $backups->latest('id')->limit(30)->get()->map(fn (Backup $b) => [
                'id' => $b->id, 'kind' => $b->kind, 'status' => $b->status, 'label' => $b->label, 'size' => $b->size, 'summary' => $b->summary,
                'message' => $b->message, 'user' => $b->user_name, 'created_at' => $b->created_at->format('d/m/Y H:i'),
                'downloadable' => $b->kind === 'respaldo' && $b->status === 'listo' && $b->path,
            ]),
            'backupCompanies' => $adminCompanies->map(fn (Company $c) => ['id' => (int) $c->id, 'name' => $c->business_name])->values(),
            'currentCompanyId' => (int) $company->id,
            'busyCompanyIds' => array_values(array_unique($busyCompanyIds)),
            'busy' => $busyCompanyIds !== [],
            'retentionDays' => config('backup.retention_days'),
            'maxUpload' => $this->companyMaxUploadMb(),
            'canRestore' => $this->canRestore(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeCompanyAdmin($request);
        $data = $request->validate([
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'company_ids' => ['required', 'array', 'min:1'],
            'company_ids.*' => ['required', 'integer', 'distinct'],
        ], [], ['password' => 'contraseña del respaldo', 'company_ids' => 'empresas']);
        $adminCompanies = $this->adminCompanies($request->user())->keyBy('id');
        $companyIds = array_values(array_unique(array_map('intval', $data['company_ids'])));
        if (array_diff($companyIds, $adminCompanies->keys()->map(fn ($id) => (int) $id)->all())) {
            throw ValidationException::withMessages(['company_ids' => 'Solo puedes respaldar empresas donde eres administrador activo.']);
        }
        foreach ($companyIds as $companyId) {
            $this->ensureCompanyIdle($companyId);
        }

        $backups = DB::transaction(fn () => collect($companyIds)->map(function (int $companyId) use ($adminCompanies, $request) {
            $company = $adminCompanies->get($companyId);

            return Backup::query()->create([
                'kind' => 'respaldo',
                'company_id' => $companyId,
                'label' => 'Manual de '.$company->business_name,
                'user_id' => $request->user()->id,
                'user_name' => $request->user()->name,
            ]);
        }));
        foreach ($backups as $backup) {
            $this->queue(new BuildCompanyBackup($backup->id, $data['password'], (int) $backup->company_id));
        }

        return back()->with('success', count($backups).' respaldo(s) en cola. Cada empresa tendrá su propio archivo y enlace de descarga.');
    }

    public function download(Request $request, Backup $backup): StreamedResponse
    {
        $companyId = $backup->company_id !== null ? (int) $backup->company_id : $this->companyFor($request)->id;
        $this->authorizeCompanyAdmin($request, $companyId);
        abort_unless($this->belongsToCompany($backup, $companyId), 404);
        abort_unless($backup->kind === 'respaldo' && $backup->status === 'listo' && $backup->path, 404);
        $company = Company::query()->findOrFail($companyId);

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
            'kind' => 'restaurar', 'company_id' => $company->id,
            'label' => 'Respaldo de '.($manifest['company']['name'] ?? '?').' del '.substr((string) ($manifest['created_at'] ?? ''), 0, 10),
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
        $companyId = $backup->company_id !== null ? (int) $backup->company_id : $this->companyFor($request)->id;
        $this->authorizeCompanyAdmin($request, $companyId);
        abort_unless($this->belongsToCompany($backup, $companyId), 404);
        abort_if(in_array($backup->status, ['pendiente', 'procesando'], true), 422);
        if ($backup->path) {
            Storage::disk(config('backup.disk'))->delete($backup->path);
        }
        $backup->delete();

        return back()->with('success', 'Respaldo eliminado.');
    }

    private function adminCompanies(User $user)
    {
        if ($user->isSuperadmin()) {
            return Company::query()->orderBy('business_name')->get();
        }

        return $user->companies()->wherePivot('active', true)->orderBy('companies.business_name')->get()
            ->filter(fn (Company $company) => Teams::forUserIn(
                $user,
                (int) $company->id,
                fn (User $u) => $u->hasRole('Administrador'),
            ))
            ->values();
    }

    private function authorizeCompanyAdmin(Request $request, ?int $companyId = null): void
    {
        $companyId ??= $this->companyFor($request)->id;
        $user = $request->user();
        abort_unless(
            $user->isSuperadmin() || ($user->belongsToCompany($companyId)
                && Teams::forUserIn($user, $companyId, fn (User $u) => $u->hasRole('Administrador'))),
            403,
            'Solo un administrador activo de la empresa puede manejar sus copias de seguridad.',
        );
    }

    private function companyFor(Request $request): Company
    {
        $company = $request->user()->company;
        abort_unless($company, 403, 'Tu usuario no está asociado a una empresa.');

        return $company;
    }

    private function belongsToCompany(Backup $backup, int $companyId): bool
    {
        if ($backup->company_id !== null) {
            return (int) $backup->company_id === $companyId;
        }

        return User::query()->whereKey($backup->user_id)->where('company_id', $companyId)->exists();
    }

    private function ensureCompanyIdle(int $companyId): void
    {
        $legacyUserIds = User::query()->select('id')->where('company_id', $companyId);
        $scope = fn ($query) => $query->where('company_id', $companyId)
            ->orWhere(fn ($legacy) => $legacy->whereNull('company_id')->whereIn('user_id', $legacyUserIds));
        Backup::query()->where($scope)->whereIn('status', ['pendiente', 'procesando'])
            ->where('updated_at', '<', now()->subHours(2))->update(['status' => 'error', 'message' => 'Se interrumpió.']);
        if (Backup::query()->where($scope)->whereIn('status', ['pendiente', 'procesando'])->exists()) {
            throw ValidationException::withMessages(['password' => 'Ya hay un respaldo o una restauración en curso para una de las empresas seleccionadas. Espera a que termine.']);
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
