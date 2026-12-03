<?php

namespace App\Services\Taxes;

use App\Models\Company;
use App\Models\TaxDeadline;
use App\Services\Mail\CompanyMailer;
use App\Services\Sales\CollectionAutomation;
use App\Support\CurrentCompany;
use Illuminate\Mail\Message;
use Illuminate\Support\Carbon;

/** Alertas por correo de los vencimientos tributarios, con el cuadre del periodo contra la DIAN. */
class TaxAlerts
{
    public function __construct(private readonly TaxCalendar $calendar, private readonly ComplianceCheck $check) {}

    /**
     * Genera los vencimientos que faltan y envía un correo con los que están a N días (según "días de anticipación")
     * y los ya vencidos sin marcar como presentados. Con $force envía todos los de los próximos 15 días.
     *
     * @return array{created:int, alerted:int, sent:bool, error:?string}
     */
    public function run(?Carbon $today = null, bool $force = false): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $s = CollectionAutomation::settings('cumplimiento');
        $out = ['created' => 0, 'alerted' => 0, 'sent' => false, 'error' => null];
        if (! $s['enabled'] && ! $force) {
            return $out;
        }
        $out['created'] = $this->calendar->generate($today);
        $days = collect(preg_split('/[\s,;]+/', (string) $s['days_before']))->filter(fn ($d) => is_numeric($d))->map(fn ($d) => (int) $d)->all();
        $due = [];
        foreach (TaxDeadline::query()->where('status', 'pendiente')->orderBy('due_date')->get() as $d) {
            $left = (int) $today->diffInDays($d->due_date, false);
            $alerted = $d->alerted ?? [];
            $key = $left < 0 ? 'vencido' : (string) $left;
            $match = $left < 0 ? ! in_array('vencido', $alerted, true) : in_array($left, $days, true) && ! in_array($key, $alerted, true);
            if ($match || ($force && $left >= -30 && $left <= 15)) {
                $due[] = [$d, $left, $key];
            }
        }
        if (! $due) {
            return $out;
        }
        $emails = collect(preg_split('/[\s,;]+/', (string) $s['emails']))->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))->values()->all();
        if (! $emails) {
            $out['error'] = 'No hay correos configurados para las alertas.';

            return $out;
        }
        if (! CompanyMailer::configured(CurrentCompany::id())) {
            $out['error'] = 'El correo de la empresa no está configurado.';

            return $out;
        }
        $items = [];
        foreach ($due as [$d, $left]) {
            $check = in_array($d->obligation, ['iva', 'retencion'], true) && $d->period_from ? $this->check->period($d->period_from->toDateString(), $d->period_to->toDateString()) : null;
            $items[] = ['d' => $d, 'left' => $left, 'check' => $check];
        }
        $company = Company::query()->find(CurrentCompany::id());
        [$fromEmail, $fromName] = CompanyMailer::from($company->id, $company->trade_name ?: $company->business_name);
        $html = view('mail.tax-alerts', ['items' => $items, 'company' => $company, 'url' => rtrim((string) config('app.url'), '/').'/contabilidad/cumplimiento'])->render();
        $overdue = collect($items)->where('left', '<', 0)->count();
        $subject = ($overdue ? "⚠ $overdue vencimiento(s) sin presentar · " : '').'Próximos vencimientos tributarios · '.($company->trade_name ?: $company->business_name);
        CompanyMailer::mailer($company->id)->send([], [], function (Message $m) use ($emails, $fromEmail, $fromName, $subject, $html) {
            $m->from($fromEmail, $fromName)->to($emails)->subject($subject)->html($html);
        });
        foreach ($due as [$d, , $key]) {
            $d->update(['alerted' => array_values(array_unique([...($d->alerted ?? []), $key]))]);
        }
        $out['alerted'] = count($due);
        $out['sent'] = true;

        return $out;
    }
}
