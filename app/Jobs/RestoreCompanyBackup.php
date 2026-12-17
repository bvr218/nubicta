<?php

namespace App\Jobs;

use App\Models\Backup;
use App\Models\Company;
use App\Models\User;
use App\Services\Backup\CompanyBackupExporter;
use App\Services\Backup\CompanyBackupImporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

class RestoreCompanyBackup implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(
        public int $backupId,
        public string $password,
        public int $companyId,
        public int $userId,
        public string $userPassword,
    ) {
        $this->onConnection(config('backup.queue_connection'))->onQueue('backups');
    }

    public function handle(CompanyBackupExporter $exporter, CompanyBackupImporter $importer): void
    {
        $restore = Backup::query()->find($this->backupId);
        $belongsToCompany = $restore && (
            ($restore->company_id !== null && (int) $restore->company_id === $this->companyId)
            || ($restore->company_id === null && User::query()->whereKey($restore->user_id)->where('company_id', $this->companyId)->exists())
        );
        if (! $restore || ! $belongsToCompany || $restore->status !== 'pendiente') {
            return;
        }
        @set_time_limit(0);
        $restore->update(['status' => 'procesando', 'company_id' => $this->companyId]);
        $user = User::query()->findOrFail($this->userId);
        $company = Company::query()->findOrFail($this->companyId);
        $disk = Storage::disk(config('backup.disk'));
        $importer->inspectForCompany($disk->path($restore->path), $this->password, $company);

        $safety = Backup::query()->create([
            'kind' => 'respaldo', 'status' => 'procesando',
            'label' => 'Automático antes de restaurar de '.$company->business_name,
            'user_id' => $user->id, 'user_name' => $user->name, 'company_id' => $this->companyId,
        ]);
        $exporter->exportForCompany($safety, $this->password, $this->companyId);

        $importer->importForCompany(
            $restore,
            $disk->path($restore->path),
            $this->password,
            $user,
            $this->userPassword,
            $this->companyId,
        );
        $restoredUserId = User::query()->where('email', $user->email)->where('company_id', $this->companyId)->value('id');
        if ($restoredUserId) {
            $restore->update(['user_id' => $restoredUserId]);
            $safety->update(['user_id' => $restoredUserId]);
        }
        $disk->delete($restore->path);
        $restore->update(['path' => null]);
    }

    public function failed(\Throwable $e): void
    {
        $companyUserIds = User::query()->select('id')->where('company_id', $this->companyId);
        Backup::query()->whereKey($this->backupId)->where(function ($query) use ($companyUserIds) {
            $query->where('company_id', $this->companyId)
                ->orWhere(fn ($legacy) => $legacy->whereNull('company_id')->whereIn('user_id', $companyUserIds));
        })
            ->update(['status' => 'error', 'message' => mb_substr($e->getMessage(), 0, 500), 'finished_at' => now()]);
        Backup::query()->where(function ($query) use ($companyUserIds) {
            $query->where('company_id', $this->companyId)
                ->orWhere(fn ($legacy) => $legacy->whereNull('company_id')->whereIn('user_id', $companyUserIds));
        })->where('status', 'procesando')
            ->where('label', 'like', 'Automático antes de restaurar de %')
            ->update(['status' => 'error', 'message' => 'Se interrumpió.']);
    }
}
