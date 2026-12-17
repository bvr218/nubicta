<?php

namespace App\Jobs;

use App\Models\Backup;
use App\Models\User;
use App\Services\Backup\CompanyBackupExporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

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
        $belongsToCompany = $backup && User::query()->whereKey($backup->user_id)->where('company_id', $this->companyId)->exists();
        if (! $backup || ! $belongsToCompany || $backup->status !== 'pendiente') {
            return;
        }
        @set_time_limit(0);
        $backup->update(['status' => 'procesando']);
        $exporter->exportForCompany($backup, $this->password, $this->companyId);
    }

    public function failed(\Throwable $e): void
    {
        $companyUserIds = User::query()->select('id')->where('company_id', $this->companyId);
        Backup::query()->whereKey($this->backupId)->whereIn('user_id', $companyUserIds)
            ->update(['status' => 'error', 'message' => mb_substr($e->getMessage(), 0, 500), 'finished_at' => now()]);
    }
}
