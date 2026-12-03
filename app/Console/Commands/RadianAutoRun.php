<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\Dian\RadianAuto;
use App\Support\CurrentCompany;
use Illuminate\Console\Command;

class RadianAutoRun extends Command
{
    protected $signature = 'radian:auto';

    protected $description = 'Envía los acuses RADIAN (030 y 032) de las facturas de proveedores a crédito de la Bandeja DIAN, si la empresa lo activó';

    public function handle(RadianAuto $auto): int
    {
        foreach (Company::query()->pluck('id') as $companyId) {
            CurrentCompany::set($companyId);
            $r = $auto->run();
            $this->info("Empresa $companyId: {$r['sent']} eventos enviados, {$r['skipped']} facturas de contado");
            foreach ($r['errors'] as $e) {
                $this->warn("  $e");
            }
        }
        CurrentCompany::set(null);

        return self::SUCCESS;
    }
}
