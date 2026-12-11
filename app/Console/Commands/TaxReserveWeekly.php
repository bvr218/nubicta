<?php

namespace App\Console\Commands;

use App\Mail\TaxReserveWeeklyMail;
use App\Models\Company;
use App\Services\Mail\CompanyMailer;
use App\Services\Taxes\TaxReserve;
use App\Support\CurrentCompany;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

class TaxReserveWeekly extends Command
{
    protected $signature = 'taxes:reserve-weekly {--date=}';

    protected $description = 'Envía el aviso semanal "Esta semana separa $X para la DIAN" a las empresas que lo activaron';

    public function handle(): int
    {
        $date = $this->option('date') ? Carbon::parse($this->option('date')) : null;
        foreach (Company::query()->get() as $company) {
            CurrentCompany::set($company->id);
            try {
                $reserve = app(TaxReserve::class);
                $settings = $reserve->settings();
                $to = array_values(array_filter($settings['emails'], fn ($e) => ! CompanyMailer::blocked($company->id, $e)));
                if (! $settings['enabled'] || ! $to) {
                    continue;
                }
                $summary = $reserve->summary($date);
                [$fromEmail, $fromName] = CompanyMailer::from($company->id, $company->business_name);
                CompanyMailer::mailer($company->id)->to($to)->send(new TaxReserveWeeklyMail($company, $summary, $fromEmail, $fromName));
                $this->info("Empresa {$company->id}: separa {$summary['missing']} (".implode(', ', $to).')');
            } catch (Throwable $e) {
                $this->error("Empresa {$company->id}: {$e->getMessage()}");
            }
        }
        CurrentCompany::set(null);

        return self::SUCCESS;
    }
}
