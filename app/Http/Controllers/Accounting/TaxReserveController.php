<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Services\Documents\JournalRegistrar;
use App\Services\Sales\CollectionAutomation;
use App\Services\Taxes\TaxCalendar;
use App\Services\Taxes\TaxReserve;
use App\Support\CurrentCompany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Contabilidad > Reserva de impuestos: "Esta semana separa $X" para la DIAN, ajustes de la cuenta de reserva y "Ya separé". */
class TaxReserveController extends Controller
{
    public const IVA_PERIODS = ['Bimestral', 'Cuatrimestral', 'No responsable'];

    public function __construct(private readonly TaxReserve $reserve) {}

    public function index(Request $request): Response
    {
        $settings = $this->reserve->settings();
        $saved = json_decode((string) DB::table('app_settings')->where('company_id', CurrentCompany::id())->where('key', 'reserva_impuestos')->value('value'), true) ?: [];

        return Inertia::render('Accounting/TaxReserve', [
            'summary' => $this->reserve->summary(),
            'settings' => $settings + ['own_emails' => (string) ($saved['emails'] ?? ''), 'iva_period' => (string) CollectionAutomation::settings('cumplimiento')['iva_period']],
            'ivaPeriods' => self::IVA_PERIODS,
            'bankAccounts' => BankAccount::query()->where('active', true)->where('kind', 'banco')->orderBy('name')->get(['id', 'name'])
                ->map(fn ($b) => ['id' => (int) $b->id, 'name' => $b->name])->values(),
            'canConfigure' => $request->user()->can('configuracion.empresa'),
            'canSeparate' => $request->user()->can('bancos.crear'),
        ]);
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['boolean'],
            'accounts' => ['array'],
            'accounts.*' => ['integer', Rule::exists('bank_accounts', 'id')->where('company_id', CurrentCompany::id())],
            'emails' => ['nullable', 'string', 'max:500'],
            'iva_period' => ['nullable', Rule::in(self::IVA_PERIODS)],
        ], ['iva_period.in' => 'La periodicidad del IVA debe ser bimestral, cuatrimestral o no responsable.']);
        DB::table('app_settings')->updateOrInsert(['company_id' => CurrentCompany::id(), 'key' => 'reserva_impuestos'], ['value' => json_encode([
            'enabled' => (bool) ($data['enabled'] ?? false),
            'accounts' => array_values(array_unique(array_map('intval', $data['accounts'] ?? []))),
            'emails' => implode(', ', TaxReserve::emails((string) ($data['emails'] ?? ''))),
        ]), 'updated_at' => now()]);

        // La periodicidad del IVA es el mismo ajuste de Cumplimiento tributario: se guarda allá y se rehacen los vencimientos.
        $compliance = CollectionAutomation::settings('cumplimiento');
        if (! empty($data['iva_period']) && $data['iva_period'] !== $compliance['iva_period']) {
            $saved = json_decode((string) DB::table('app_settings')->where('company_id', CurrentCompany::id())->where('key', 'cumplimiento')->value('value'), true) ?: [];
            DB::table('app_settings')->updateOrInsert(['company_id' => CurrentCompany::id(), 'key' => 'cumplimiento'],
                ['value' => json_encode(['iva_period' => $data['iva_period']] + $saved, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            app(TaxCalendar::class)->generate();
        }

        return back()->with('success', 'Ajustes de la reserva de impuestos guardados.');
    }

    /** "Ya separé $X": contabiliza el traslado de la cuenta operativa a la cuenta de reserva. */
    public function separate(Request $request, JournalRegistrar $journal): RedirectResponse
    {
        $reserves = $this->reserve->settings()['accounts'];
        $data = $request->validate([
            'from_id' => ['required', 'integer', 'different:to_id', Rule::notIn($reserves), Rule::exists('bank_accounts', 'id')->where('company_id', CurrentCompany::id())],
            'to_id' => ['required', 'integer', Rule::in($reserves)],
            'value' => ['required', 'numeric', 'min:1'],
            'date' => ['required', 'date', 'before_or_equal:today'],
        ], ['to_id.in' => 'La cuenta destino debe ser una cuenta de reserva de impuestos.', 'from_id.not_in' => 'La cuenta de origen no puede ser otra cuenta de reserva: así la reserva no crece.',
            'date.before_or_equal' => 'Registra el traslado cuando ya se haya hecho (fecha de hoy o anterior).']);
        $from = BankAccount::query()->findOrFail($data['from_id']);
        $to = BankAccount::query()->findOrFail($data['to_id']);
        $entry = $journal->moneyTransfer(['date' => $data['date'], 'observations' => 'Reserva de impuestos: separado para la DIAN',
            'items' => [['from_id' => $from->account_id, 'to_id' => $to->account_id, 'value' => $data['value']]]]);

        return back()->with('success', 'Listo: $'.number_format((float) $data['value'], 0, ',', '.')." trasladados a {$to->name} ({$entry->name}).");
    }
}
