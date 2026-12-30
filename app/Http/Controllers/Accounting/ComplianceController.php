<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Receipt;
use App\Models\TaxDeadline;
use App\Services\Accounting\FinanceReports;
use App\Services\Sales\CollectionAutomation;
use App\Services\Taxes\ComplianceCheck;
use App\Services\Taxes\TaxCalendar;
use App\Support\CurrentCompany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Contabilidad > Cumplimiento tributario: vencimientos, cuadre contra la DIAN, margen por producto y flujo de caja. */
class ComplianceController extends Controller
{
    public function index(Request $request, ComplianceCheck $check, TaxCalendar $calendar, FinanceReports $finance): Response
    {
        $s = CollectionAutomation::settings('cumplimiento');
        if ($s['enabled'] && ! TaxDeadline::query()->exists()) {
            $calendar->generate();
        }
        [$from, $to] = $this->period($request);
        $today = now()->startOfDay();
        $deadlines = TaxDeadline::query()->orderBy('due_date')->orderBy('id')->get()->map(fn (TaxDeadline $d) => $this->row($d, $today))->values();
        $flow = $finance->cashFlow(8);

        return Inertia::render('Accounting/Compliance', [
            'deadlines' => $deadlines,
            'today' => $today->toDateString(),
            'excludedDocuments' => $this->excludedDocuments(),
            'check' => $check->period($from, $to),
            'flow' => $flow,
            'filters' => ['desde' => $from, 'hasta' => $to, 'meses' => (int) $request->input('meses', 4)],
            'settings' => ['enabled' => (bool) $s['enabled'], 'digit' => TaxCalendar::digit(Company::query()->find(CurrentCompany::id())), 'iva_period' => $s['iva_period'],
                'radian_auto' => (bool) $s['radian_auto'], 'emails' => $s['emails']],
            'obligations' => TaxDeadline::OBLIGATIONS,
            'statuses' => TaxDeadline::STATUSES,
            'canEdit' => $request->user()->can('contabilidad.editar'),
        ]);
    }

    public function searchDocuments(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:40']]);
        $term = trim($data['q'] ?? '');
        if ($term === '') {
            return response()->json([]);
        }

        $journals = JournalEntry::query()->where('company_id', CurrentCompany::id())->where('status', '!=', 'annulled')->where('name', 'like', "%$term%")
            ->orderByDesc('date')->limit(20)->get(['id', 'name', 'date'])
            ->map(fn (JournalEntry $d) => ['id' => $d->id, 'kind' => 'journal', 'name' => $d->name, 'date' => $d->date->toDateString(), 'type' => 'Comprobante contable']);
        $receipts = Receipt::query()->where('company_id', CurrentCompany::id())->where('type', 'RP')->where('status', '!=', 'annulled')->where('name', 'like', "%$term%")
            ->orderByDesc('date')->limit(20)->get(['id', 'name', 'date'])
            ->map(fn (Receipt $d) => ['id' => $d->id, 'kind' => 'receipt', 'name' => $d->name, 'date' => $d->date->toDateString(), 'type' => 'Recibo de pago']);

        return response()->json($journals->concat($receipts)->sortByDesc('date')->values());
    }

    public function excludeDocument(Request $request): RedirectResponse
    {
        $data = $request->validate(['kind' => ['required', Rule::in(['journal', 'receipt'])], 'id' => ['required', 'integer']]);
        $document = $data['kind'] === 'journal'
            ? JournalEntry::query()->where('company_id', CurrentCompany::id())->where('status', '!=', 'annulled')->findOrFail($data['id'])
            : Receipt::query()->where('company_id', CurrentCompany::id())->where('type', 'RP')->where('status', '!=', 'annulled')->findOrFail($data['id']);
        $cid = CurrentCompany::id();
        if (DB::table('compliance_excluded_documents')->where('company_id', $cid)->where('document', $document->name)->exists()) {
            throw ValidationException::withMessages(['document' => 'El comprobante ya está excluido.']);
        }
        DB::table('compliance_excluded_documents')->insert([
            'company_id' => $cid, 'document' => $document->name, 'kind' => $data['kind'],
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return back()->with('success', 'Comprobante excluido del cuadre.');
    }

    public function includeDocument(int $id): RedirectResponse
    {
        $deleted = DB::table('compliance_excluded_documents')->where('company_id', CurrentCompany::id())->where('id', $id)->delete();
        abort_unless($deleted, 404);

        return back()->with('success', 'Comprobante incluido nuevamente en el cuadre.');
    }

    private function excludedDocuments(): array
    {
        $cid = CurrentCompany::id();
        $excluded = DB::table('compliance_excluded_documents')->where('company_id', $cid)->orderBy('id')->get();
        $journals = JournalEntry::query()->where('company_id', $cid)->whereIn('name', $excluded->where('kind', 'journal')->pluck('document'))->get()->keyBy('name');
        $receipts = Receipt::query()->where('company_id', $cid)->whereIn('name', $excluded->where('kind', 'receipt')->pluck('document'))->get()->keyBy('name');
        $typeIds = $journals->concat($receipts)->pluck('document_type_id')->filter()->unique();
        $types = DB::table('document_types')->where('company_id', $cid)->whereIn('id', $typeIds)->pluck('name', 'id');
        $totals = DB::table('ledger_lines')->where('company_id', $cid)->whereIn('document', $excluded->pluck('document'))
            ->groupBy('document')->selectRaw('document, sum(debit) debit, sum(credit) credit')->get()->keyBy('document');

        return $excluded->map(function ($excluded) use ($journals, $receipts, $types, $totals) {
            $document = $excluded->kind === 'journal' ? $journals->get($excluded->document) : $receipts->get($excluded->document);
            $total = $totals->get($excluded->document);
            $type = $excluded->kind === 'journal' ? 'Comprobante contable' : 'Recibo de pago';
            $typeName = $types->get($document?->document_type_id);
            $debit = $total?->debit ?? ($document instanceof JournalEntry ? $document->debit : $document?->total);
            $credit = $total?->credit ?? ($document instanceof JournalEntry ? $document->credit : $document?->total);

            return [
                'id' => $excluded->id, 'name' => $excluded->document,
                'date' => $document?->date?->toDateString(), 'type' => $typeName ? "$type · $typeName" : $type,
                'observations' => $document?->observations, 'debit' => $debit === null ? null : (float) $debit, 'credit' => $credit === null ? null : (float) $credit,
                'annulled' => ! $document || $document->status === 'annulled',
            ];
        })->all();
    }

    public function generate(TaxCalendar $calendar): RedirectResponse
    {
        $n = $calendar->generate();

        return back()->with('success', $n ? "Se crearon $n vencimientos." : 'No hay vencimientos nuevos por crear.');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'obligation' => ['required', Rule::in(array_keys(TaxDeadline::OBLIGATIONS))], 'label' => ['required', 'string', 'max:160'],
            'due_date' => ['required', 'date'], 'period_from' => ['nullable', 'date'], 'period_to' => ['nullable', 'date', 'after_or_equal:period_from'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [], ['label' => 'descripción', 'due_date' => 'fecha de vencimiento']);
        abort_if(TaxDeadline::query()->where('obligation', $data['obligation'])->where('label', $data['label'])->exists(), 422, 'Ya existe un vencimiento con esa descripción.');
        TaxDeadline::create($data + ['generated' => false, 'confirmed' => true]);

        return back()->with('success', 'Vencimiento agregado.');
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $d = TaxDeadline::query()->findOrFail($id);
        $data = $request->validate([
            'due_date' => ['required', 'date'], 'confirmed' => ['boolean'], 'status' => ['required', Rule::in(array_keys(TaxDeadline::STATUSES))],
            'notes' => ['nullable', 'string', 'max:1000'],
            'declared' => ['nullable', 'array'], 'declared.*' => ['nullable', 'numeric'],
        ]);
        $declared = collect($data['declared'] ?? [])->filter(fn ($v) => $v !== null && $v !== '')->map(fn ($v) => (float) $v)->all();
        $d->update([
            'due_date' => $data['due_date'], 'confirmed' => (bool) ($data['confirmed'] ?? $d->confirmed), 'status' => $data['status'], 'notes' => $data['notes'] ?? null,
            'declared' => $declared ?: null, 'filed_at' => $data['status'] === 'pendiente' ? null : ($d->filed_at ?? now()),
        ]);

        return back()->with('success', 'Vencimiento actualizado.');
    }

    public function destroy(int $id): RedirectResponse
    {
        $d = TaxDeadline::query()->findOrFail($id);
        abort_if($d->generated, 422, 'Los vencimientos calculados por nubicta no se borran: márcalos como "No aplica".');
        $d->delete();

        return back()->with('success', 'Vencimiento eliminado.');
    }

    /** Periodo del cuadre: el pedido o, por defecto, el último bimestre cerrado. */
    private function period(Request $request): array
    {
        $from = $request->input('desde');
        $to = $request->input('hasta');
        if ($from && $to && strtotime($from) && strtotime($to) && $from <= $to) {
            return [Carbon::parse($from)->toDateString(), Carbon::parse($to)->toDateString()];
        }
        $m = now()->month;
        $start = Carbon::create(now()->year, $m % 2 === 0 ? $m - 1 : $m, 1)->subMonths(2);

        return [$start->toDateString(), $start->copy()->addMonth()->endOfMonth()->toDateString()];
    }

    private function row(TaxDeadline $d, Carbon $today): array
    {
        return [
            'id' => $d->id, 'obligation' => $d->obligation, 'obligation_label' => TaxDeadline::OBLIGATIONS[$d->obligation] ?? $d->obligation, 'label' => $d->label,
            'due_date' => $d->due_date->toDateString(), 'due_text' => $d->due_date->copy()->locale('es')->translatedFormat('D j M Y'), 'left' => (int) $today->diffInDays($d->due_date, false),
            'confirmed' => $d->confirmed, 'generated' => $d->generated, 'status' => $d->status, 'status_label' => TaxDeadline::STATUSES[$d->status] ?? $d->status,
            'declared' => $d->declared ?? (object) [], 'notes' => $d->notes, 'period_from' => $d->period_from?->toDateString(), 'period_to' => $d->period_to?->toDateString(),
        ];
    }
}
