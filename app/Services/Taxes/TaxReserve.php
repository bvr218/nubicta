<?php

namespace App\Services\Taxes;

use App\Models\BankAccount;
use App\Models\TaxDeadline;
use App\Services\Sales\CollectionAutomation;
use App\Support\CurrentCompany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reserva de impuestos: lo que se le debe a la DIAN por saldo contable (catálogo config/tax_reserve.php) contra el saldo
 * de las cuentas bancarias marcadas como reserva. "Esta semana separa $X" = lo que falta.
 */
class TaxReserve
{
    public const MONTHS = ['', 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

    private bool $calendarGenerated = false;

    public function __construct(private readonly ComplianceCheck $check, private readonly TaxCalendar $calendar) {}

    /** @return array{enabled: bool, accounts: list<int>, emails: list<string>} */
    public function settings(): array
    {
        $saved = json_decode((string) DB::table('app_settings')->where('company_id', CurrentCompany::id())->where('key', 'reserva_impuestos')->value('value'), true) ?: [];
        $emails = self::emails((string) ($saved['emails'] ?? ''));

        return [
            'enabled' => (bool) ($saved['enabled'] ?? false),
            'accounts' => array_values(array_map('intval', (array) ($saved['accounts'] ?? []))),
            'emails' => $emails ?: self::emails((string) (CollectionAutomation::settings('cumplimiento')['emails'] ?? '')),
        ];
    }

    /** @return list<string> */
    public static function emails(string $list): array
    {
        return array_values(array_unique(array_filter(preg_split('/[,;\s]+/', strtolower($list)) ?: [], fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))));
    }

    public function summary(?Carbon $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $date = $today->toDateString();
        $compliance = CollectionAutomation::settings('cumplimiento');
        $ivaPeriod = (string) ($compliance['iva_period'] ?? 'Bimestral');
        $applies = ['iva' => $ivaPeriod !== 'No responsable', 'retencion' => (bool) ($compliance['withholding'] ?? true)];

        $obligations = [];
        foreach (config('tax_reserve.obligations') as $key => $o) {
            if (! $o['enabled'] || ! ($applies[$key] ?? true)) {
                continue;
            }
            $net = $this->balance([...$o['accounts'], ...$o['less']], $date);
            $deadline = $this->nextDeadline($o['calendar'], $today);
            $obligations[] = [
                'key' => $key, 'label' => $o['label'], 'owed' => round(max(0, $net), 2), 'credit_balance' => round(max(0, -$net), 2),
                'due_date' => $deadline?->due_date->toDateString(), 'due_label' => $deadline?->label,
                'days_left' => $deadline ? (int) $today->diffInDays($deadline->due_date) : null,
            ];
        }

        $settings = $this->settings();
        $reserveAccounts = BankAccount::query()->whereIn('id', $settings['accounts'] ?: [0])->orderBy('name')->get()
            ->map(fn (BankAccount $b) => ['id' => (int) $b->id, 'name' => $b->name, 'balance' => round($b->balance($date), 2)])->values()->all();
        $total = round(array_sum(array_column($obligations, 'owed')), 2);
        $reserve = round(array_sum(array_column($reserveAccounts, 'balance')), 2);
        $missing = round(max(0, $total - $reserve), 2);
        $urgentDays = (int) config('tax_reserve.urgent_days', 10);
        $urgent = $missing > 0 && collect($obligations)->contains(fn ($o) => $o['owed'] > 0 && $o['days_left'] !== null && $o['days_left'] <= $urgentDays);

        $bankAccountIds = BankAccount::query()->where('active', true)->pluck('account_id');
        $lastBank = DB::table('ledger_lines')->where('company_id', CurrentCompany::id())->whereIn('account_id', $bankAccountIds)->where('date', '<=', $date)->max('date');

        [$vatMonths, $projection, $vatPeriod] = $applies['iva'] ? $this->vatMonths($today, $ivaPeriod) : [[], null, null];

        return [
            'date' => $date, 'obligations' => $obligations, 'total' => $total, 'reserve' => $reserve, 'missing' => $missing, 'urgent' => $urgent,
            'reserve_accounts' => $reserveAccounts, 'last_bank_date' => $lastBank ? substr((string) $lastBank, 0, 10) : null,
            'vat_months' => $vatMonths, 'vat_projection' => $projection, 'vat_period' => $vatPeriod,
            'withholding_detail' => $applies['retencion'] ? $this->withholdingDetail($today) : [],
        ];
    }

    /**
     * Vencimiento que manda para la obligación: el más antiguo vencido y sin presentar/pagar; si no hay, el próximo pendiente.
     * Los marcados presentada, pagada o no aplica no cuentan. Si no hay ninguno futuro, genera el calendario una vez.
     */
    public function nextDeadline(string $obligation, Carbon $today): ?TaxDeadline
    {
        $open = fn () => TaxDeadline::query()->where('obligation', $obligation)->whereNotIn('status', ['presentada', 'pagada', 'no_aplica']);
        $overdue = $open()->whereDate('due_date', '<', $today->toDateString())->orderBy('due_date')->first();
        if ($overdue) {
            return $overdue;
        }
        $find = fn () => $open()->whereDate('due_date', '>=', $today->toDateString())->orderBy('due_date')->first();
        $deadline = $find();
        if (! $deadline && ! $this->calendarGenerated) {
            $this->calendarGenerated = true;
            $this->calendar->generate($today);
            $deadline = $find();
        }

        return $deadline;
    }

    /** Crédito − débito acumulado a la fecha de las cuentas que empiezan por los prefijos, sin el cierre de año. */
    private function balance(array $prefixes, string $date): float
    {
        return (float) DB::table('ledger_lines')->where('company_id', CurrentCompany::id())->where('date', '<=', $date)->where('document', 'not like', 'CC-998-%')
            ->where(fn ($q) => collect($prefixes)->each(fn ($p) => $q->orWhere('account_code', 'like', "$p%")))
            ->selectRaw('coalesce(sum(credit) - sum(debit), 0) v')->value('v');
    }

    /** @return array{0: list<array>, 1: ?float, 2: array{from: string, to: string}} */
    private function vatMonths(Carbon $today, string $ivaPeriod): array
    {
        $size = $ivaPeriod === 'Cuatrimestral' ? 4 : 2;
        $start = Carbon::create($today->year, intdiv($today->month - 1, $size) * $size + 1, 1);
        $end = $start->copy()->addMonthsNoOverflow($size - 1)->endOfMonth()->startOfDay();
        $rows = [];
        $cumulative = 0.0;
        for ($m = $start->copy(); $m->lte($today); $m->addMonthNoOverflow()) {
            $to = $m->copy()->endOfMonth()->min($today);
            [$generated, $deductible] = $this->check->vatSplit($m->toDateString(), $to->toDateString());
            $net = $generated - $deductible;
            $cumulative += $net;
            $rows[] = ['month' => $m->format('Y-m'), 'label' => self::MONTHS[$m->month].($to->lt($m->copy()->endOfMonth()->startOfDay()) ? ' (a hoy)' : ''),
                'generated' => round($generated, 2), 'deductible' => round($deductible, 2), 'net' => round($net, 2), 'cumulative' => round($cumulative, 2)];
        }
        $elapsed = (int) $start->diffInDays($today) + 1;
        $days = (int) $start->diffInDays($end) + 1;

        return [$rows, round($cumulative / $elapsed * $days, 2), ['from' => $start->toDateString(), 'to' => $end->toDateString()]];
    }

    /** Retención causada en el mes en curso por subcuenta de 2365 y 2367. */
    private function withholdingDetail(Carbon $today): array
    {
        $cid = CurrentCompany::id();

        return DB::table('ledger_lines as l')->leftJoin('accounts as a', fn ($j) => $j->on('a.code', '=', 'l.account_code')->where('a.company_id', '=', $cid))
            ->where('l.company_id', $cid)->whereBetween('l.date', [$today->copy()->startOfMonth()->toDateString(), $today->toDateString()])
            ->where('l.document', 'not like', 'CC-998-%')
            ->where(fn ($q) => collect(config('tax_reserve.obligations.retencion.accounts'))->each(fn ($p) => $q->orWhere('l.account_code', 'like', "$p%")))
            ->groupBy('l.account_code')->orderBy('l.account_code')
            ->selectRaw('l.account_code, max(a.name) name, sum(l.credit) - sum(l.debit) value')->get()
            ->filter(fn ($r) => abs((float) $r->value) >= 0.01)
            ->map(fn ($r) => ['account_code' => $r->account_code, 'name' => $r->name ?? $r->account_code, 'value' => round((float) $r->value, 2)])->values()->all();
    }
}
