<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\Taxes\TaxAlerts;
use App\Support\CurrentCompany;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

class TaxAlertsRun extends Command
{
    protected $signature = 'taxes:alerts {--date=} {--force}';

    protected $description = 'Genera los vencimientos tributarios y envía las alertas por correo con el cuadre contra la DIAN';

    public function handle(TaxAlerts $alerts): int
    {
        $date = $this->option('date') ? Carbon::parse($this->option('date')) : null;
        foreach (Company::query()->pluck('id') as $companyId) {
            CurrentCompany::set($companyId);
            try {
                $r = $alerts->run($date, (bool) $this->option('force'));
                $this->info("Empresa $companyId: {$r['created']} vencimientos nuevos, {$r['alerted']} en la alerta".($r['sent'] ? ' (correo enviado)' : '').($r['error'] ? " — {$r['error']}" : ''));
            } catch (Throwable $e) {
                $this->error("Empresa $companyId: {$e->getMessage()}");
            }
        }
        CurrentCompany::set(null);

        return self::SUCCESS;
    }
}
