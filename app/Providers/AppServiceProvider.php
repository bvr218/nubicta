<?php

namespace App\Providers;

use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(\App\Services\Documents\Numbering::class);
        $this->app->scoped(\App\Services\Api\Webhooks::class);
        $this->app->bind(\App\Http\Controllers\Settings\BackupController::class, \App\Http\Controllers\Settings\CompanyBackupController::class);
        $this->app->bind(\App\Http\Middleware\LogoutAfterRestore::class, \App\Http\Middleware\CompanyLogoutAfterRestore::class);
        $this->app->bind(\App\Services\Backup\BackupExporter::class, \App\Services\Backup\CompanyBackupExporter::class);
        $this->app->bind(\App\Services\Backup\BackupImporter::class, \App\Services\Backup\CompanyBackupImporter::class);
    }

    public function boot(): void
    {   
        if (request()->header('x-forwarded-proto') == 'https') {
            URL::forceScheme('https');
        }
        Gate::before(function ($user, string $ability) {
            if ($ability === 'superadmin') {
                return $user->isSuperadmin();
            }

            return $user->isSuperadmin() || $user->hasRole('Administrador') ? true : null;
        });

        Event::listen(MigrationsEnded::class, function (MigrationsEnded $event): void {
            if ($event->method !== 'up' || app()->runningUnitTests() || ! Schema::hasColumn('users', 'is_superadmin')) {
                return;
            }
            if (! \App\Models\User::query()->where('is_superadmin', true)->exists() && defined('STDOUT')) {
                fwrite(STDOUT, "\n\033[30;43m AVISO: no hay superadmins configurados. Ejecuta manualmente: php artisan superadmins:crear \033[0m\n");
            }
        });
        \App\Services\Api\Webhooks::boot();
    }
}
