<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\RetentionCertificate;
use App\Services\Accounting\ReceivedWithholdings;
use App\Services\Mail\CompanyMailer;
use App\Support\CurrentCompany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/** Contabilidad > Certificados de retención por recibir: quién nos retuvo, pedirle el certificado por correo y marcarlo recibido. */
class ReceivedCertificatesController extends Controller
{
    public function __construct(private readonly ReceivedWithholdings $withholdings) {}

    public function index(Request $request): Response
    {
        $year = $this->year($request);
        $rows = $this->withholdings->rows($year);

        return Inertia::render('Accounting/ReceivedCertificates', [
            'year' => $year,
            'rows' => $rows,
            'cc' => ReceivedWithholdings::ccList(),
            'statuses' => RetentionCertificate::STATUSES,
            'mailReady' => CompanyMailer::configured(CurrentCompany::id()),
            'canEdit' => $request->user()->can('contabilidad.editar'),
        ]);
    }

    /** Pide el certificado a uno o varios clientes. Para uno solo se pueden cambiar el destinatario y las copias. */
    public function request(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'anio' => ['required', 'integer', 'min:2000', 'max:2100'], 'contact_ids' => ['required', 'array', 'min:1'], 'contact_ids.*' => ['integer'],
            'to' => ['nullable', 'email'], 'cc' => ['nullable', 'array'], 'cc.*' => ['email'],
        ]);
        $rows = collect($this->withholdings->rows((int) $data['anio']))->keyBy('contact_id');
        $single = count($data['contact_ids']) === 1;
        $sent = 0;
        $skipped = [];
        foreach ($data['contact_ids'] as $id) {
            $row = $rows[(int) $id] ?? null;
            if (! $row) {
                continue;
            }
            try {
                $this->withholdings->request((int) $data['anio'], $row, $single ? ($data['to'] ?? null) : null, array_key_exists('cc', $data) && $data['cc'] !== null ? $data['cc'] : null);
                $sent++;
            } catch (Throwable $e) {
                $skipped[] = "{$row['name']}: {$e->getMessage()}";
            }
        }
        $msg = $sent ? "Se envió la solicitud a $sent cliente".($sent === 1 ? '' : 's').'.' : 'No se envió ninguna solicitud.';

        return back()->with($sent ? 'success' : 'error', $msg.($skipped ? ' Sin enviar: '.implode('; ', $skipped).'.' : ''));
    }

    /** Marca el certificado como recibido con el valor certificado y, si viene, el PDF. */
    public function receive(Request $request, int $contact): RedirectResponse
    {
        $data = $request->validate([
            'anio' => ['required', 'integer', 'min:2000', 'max:2100'], 'certified_amount' => ['required', 'numeric', 'min:0'],
            'file' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'], 'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $row = collect($this->withholdings->rows((int) $data['anio']))->firstWhere('contact_id', $contact);
        abort_unless($row, 404);
        $record = RetentionCertificate::query()->firstOrNew(['company_id' => CurrentCompany::id(), 'year' => (int) $data['anio'], 'contact_id' => $contact]);
        $record->fill(['status' => 'recibido', 'received_at' => now(), 'certified_amount' => (float) $data['certified_amount'], 'notes' => $data['notes'] ?? $record->notes])->save();
        if ($request->hasFile('file')) {
            Attachment::store($record, $request->file('file'));
        }
        $diff = round((float) $data['certified_amount'] - $row['total'], 2);

        return back()->with(abs($diff) > 1 ? 'error' : 'success', abs($diff) > 1
            ? "Certificado de {$row['name']} guardado, pero NO cuadra: certifica $".number_format((float) $data['certified_amount'], 0, ',', '.').' y en contabilidad hay $'.number_format($row['total'], 0, ',', '.').'.'
            : "Certificado de {$row['name']} recibido; cuadra con la contabilidad.");
    }

    /** Vuelve a pendiente (por ejemplo, si se marcó recibido por error). */
    public function reopen(Request $request, int $contact): RedirectResponse
    {
        $year = (int) $request->validate(['anio' => ['required', 'integer']])['anio'];
        RetentionCertificate::query()->where('year', $year)->where('contact_id', $contact)
            ->update(['status' => 'pendiente', 'received_at' => null, 'certified_amount' => null]);

        return back()->with('success', 'Certificado marcado como pendiente.');
    }

    /** Hasta marzo se muestra el año anterior (cuando se piden los certificados); después, el año en curso. */
    private function year(Request $request): int
    {
        return (int) $request->input('anio', now()->month <= 3 ? now()->year - 1 : now()->year);
    }
}
