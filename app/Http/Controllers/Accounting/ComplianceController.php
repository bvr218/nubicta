<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\TaxDeadline;
use App\Services\Accounting\FinanceReports;
use App\Services\Sales\CollectionAutomation;
use App\Services\Taxes\ComplianceCheck;
use App\Services\Taxes\TaxCalendar;
use App\Support\CurrentCompany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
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
        $deadlines = TaxDeadline::query()
            ->where(fn ($q) => $q->where('due_date', '>=', $today->copy()->subDays(45))->orWhere('status', 'pendiente'))
            ->where('due_date', '<=', $today->copy()->addMonths((int) $request->input('meses', 4)))
            ->orderBy('due_date')->orderBy('id')->get()->map(fn (TaxDeadline $d) => $this->row($d, $today))->values();
        $flow = $finance->cashFlow(8);

        return Inertia::render('Accounting/Compliance', [
            'deadlines' => $deadlines,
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

    /** Periodo del cuadre: el pedido o, por defecto, el último periodo de IVA cerrado (bimestre o cuatrimestre según los ajustes). */
    private function period(Request $request): array
    {
        $from = $request->input('desde');
        $to = $request->input('hasta');
        if ($from && $to && strtotime($from) && strtotime($to) && $from <= $to) {
            return [Carbon::parse($from)->toDateString(), Carbon::parse($to)->toDateString()];
        }
        $size = (CollectionAutomation::settings('cumplimiento')['iva_period'] ?? 'Bimestral') === 'Cuatrimestral' ? 4 : 2;
        $start = Carbon::create(now()->year, intdiv(now()->month - 1, $size) * $size + 1, 1)->subMonths($size);

        return [$start->toDateString(), $start->copy()->addMonths($size - 1)->endOfMonth()->toDateString()];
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
