<?php

namespace App\Jobs;

use App\Models\Backup;
use App\Models\User;
use App\Services\Backup\CompanyBackupExporter;
use App\Support\Multiempresa\Teams;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

class BuildCompanyBackup implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public int $backupId, public string $password, public int $companyId)
    {
        $this->onConnection(config('backup.queue_connection'))->onQueue('backups');
    }

    public function handle(CompanyBackupExporter $exporter): void
    {
        $backup = Backup::query()->find($this->backupId);
        $belongsToCompany = $backup && (
            ($backup->company_id !== null && (int) $backup->company_id === $this->companyId)
            || ($backup->company_id === null && User::query()->whereKey($backup->user_id)->where('company_id', $this->companyId)->exists())
        );
        if (! $backup || ! $belongsToCompany || $backup->status !== 'pendiente') {
            return;
        }
        $user = User::query()->find($backup->user_id);
        if (! $user || (! $user->isSuperadmin() && (
            ! $user->belongsToCompany($this->companyId)
            || ! Teams::forUserIn($user, $this->companyId, fn (User $u) => $u->hasRole('Administrador'))
        ))) {
            throw new RuntimeException('El usuario ya no es administrador activo de la empresa del respaldo.');
        }
        @set_time_limit(0);
        $backup->update(['status' => 'procesando']);
        $exporter->exportForCompany($backup, $this->password, $this->companyId);
    }

    public function failed(\Throwable $e): void
    {
        $companyUserIds = User::query()->select('id')->where('company_id', $this->companyId);
        Backup::query()->whereKey($this->backupId)->where(function ($query) use ($companyUserIds) {
            $query->where('company_id', $this->companyId)
                ->orWhere(fn ($legacy) => $legacy->whereNull('company_id')->whereIn('user_id', $companyUserIds));
        })
            ->update(['status' => 'error', 'message' => mb_substr($e->getMessage(), 0, 500), 'finished_at' => now()]);
    }
}
