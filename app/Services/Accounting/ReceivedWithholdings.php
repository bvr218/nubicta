<?php

namespace App\Services\Accounting;

use App\Mail\RetentionCertificateRequestMail;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\Contact;
use App\Models\RetentionCertificate;
use App\Services\Mail\CompanyMailer;
use App\Services\Sales\CollectionAutomation;
use App\Support\CurrentCompany;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Retenciones que los clientes le practicaron a la empresa (cuentas 1355 a favor), por tercero y año,
 * y el control de los certificados que esos clientes deben expedir (art. 381 E.T.).
 */
class ReceivedWithholdings
{
    /** Subcuentas del PUC por tipo; la autorretención (135519) no lleva certificado de un tercero. */
    public const TYPES = ['renta' => '135515', 'iva' => '135517', 'ica' => '135518'];

    public const LABELS = ['renta' => 'Retención en la fuente', 'iva' => 'Retención de IVA', 'ica' => 'Retención de ICA'];

    /** @return list<array<string, mixed>> una fila por tercero que nos retuvo en el año */
    public function rows(int $year): array
    {
        $cid = CurrentCompany::id();
        [$from, $to] = ["$year-01-01", "$year-12-31"];
        $case = 'case '.collect(self::TYPES)->map(fn ($p, $k) => "when account_code like '$p%' then '$k'")->implode(' ').' end';
        $lines = DB::table('ledger_lines')->where('company_id', $cid)->whereBetween('date', [$from, $to])->whereNotNull('contact_id')
            ->where(fn ($q) => collect(self::TYPES)->each(fn ($p) => $q->orWhere('account_code', 'like', "$p%")))
            ->where('document', 'not like', 'CC-998-%')
            ->groupBy('contact_id', 'document', DB::raw($case))->selectRaw("contact_id, document, $case kind, sum(debit) - sum(credit) v")->get();

        $values = [];
        foreach ($lines as $l) {
            $values[$l->contact_id][$l->kind] = ($values[$l->contact_id][$l->kind] ?? 0) + (float) $l->v;
        }
        $bases = $this->bases($lines, $from, $to);
        $records = RetentionCertificate::query()->where('year', $year)->get()->keyBy('contact_id');
        $contacts = Contact::query()->whereIn('id', array_keys($values))->get()->keyBy('id');

        $rows = [];
        foreach ($values as $contactId => $v) {
            $total = round(array_sum($v), 2);
            if ($total < 1) {
                continue;
            }
            $c = $contacts[$contactId] ?? null;
            $r = $records[$contactId] ?? null;
            $rows[] = [
                'contact_id' => (int) $contactId, 'name' => (string) $c?->name, 'identification' => trim($c?->identification.($c?->dv !== null && $c?->dv !== '' ? '-'.$c->dv : '')),
                'email' => (string) ($c?->email ?: \App\Models\ContactPerson::query()->where('contact_id', $contactId)->whereNotNull('email')->where('email', '!=', '')->orderBy('id')->value('email')),
                'renta' => round($v['renta'] ?? 0, 2), 'iva' => round($v['iva'] ?? 0, 2), 'ica' => round($v['ica'] ?? 0, 2), 'total' => $total,
                'base_renta' => round($bases[$contactId]['renta'] ?? 0, 2), 'base_iva' => round($bases[$contactId]['iva'] ?? 0, 2), 'base_ica' => round($bases[$contactId]['ica'] ?? 0, 2),
                'status' => $r?->status ?? 'pendiente', 'requested_at' => $r?->requested_at?->toDateString(), 'request_count' => (int) ($r?->request_count ?? 0),
                'sent_to' => $r?->sent_to, 'received_at' => $r?->received_at?->toDateString(), 'certified_amount' => $r?->certified_amount,
                'mismatch' => $r?->certified_amount !== null && abs($r->certified_amount - $total) > 1,
                'attachments' => $r ? Attachment::listFor($r) : [],
            ];
        }
        usort($rows, fn ($a, $b) => $b['total'] <=> $a['total']);

        return $rows;
    }

    /**
     * Base de cada retención por tercero y tipo. Si la retención va en la factura, la base son sus ingresos (para ReteIVA, el IVA);
     * si se aplicó al recibir el pago, la base es la que guardó el recibo de caja.
     *
     * @return array<int, array<string, float>>
     */
    private function bases($lines, string $from, string $to): array
    {
        $cid = CurrentCompany::id();
        $out = [];
        foreach ($lines->chunk(500) as $chunk) {
            $docs = $chunk->pluck('document')->unique()->values();
            $income = DB::table('ledger_lines')->where('company_id', $cid)->whereIn('document', $docs)->where('account_code', 'like', '4%')
                ->groupBy('document')->selectRaw('document, sum(credit) - sum(debit) v')->pluck('v', 'document');
            $vat = DB::table('ledger_lines')->where('company_id', $cid)->whereIn('document', $docs)->where('account_code', 'like', config('exogena.iva', '2408').'%')
                ->groupBy('document')->selectRaw('document, sum(credit) - sum(debit) v')->pluck('v', 'document');
            foreach ($chunk as $l) {
                if ((float) $l->v == 0.0) {
                    continue;
                }
                $b = (float) (($l->kind === 'iva' ? $vat : $income)[$l->document] ?? 0);
                $out[$l->contact_id][$l->kind] = ($out[$l->contact_id][$l->kind] ?? 0) + ($l->v < 0 ? -$b : $b);
            }
        }
        $adjust = DB::table('receipt_item_adjustments as a')->join('receipt_items as i', 'i.id', '=', 'a.receipt_item_id')->join('receipts as r', 'r.id', '=', 'i.receipt_id')
            ->join('accounts as ac', 'ac.id', '=', 'a.account_id')->where('r.company_id', $cid)->whereBetween('r.date', [$from, $to])->where('r.status', '!=', 'annulled')
            ->where(fn ($q) => collect(self::TYPES)->each(fn ($p) => $q->orWhere('ac.code', 'like', "$p%")))
            ->select('r.contact_id', 'ac.code', 'a.base')->get();
        foreach ($adjust as $a) {
            $kind = collect(self::TYPES)->search(fn ($p) => str_starts_with($a->code, $p));
            $out[$a->contact_id][$kind] = ($out[$a->contact_id][$kind] ?? 0) + (float) $a->base;
        }

        return $out;
    }

    /** Envía la solicitud del certificado al cliente con copia a los correos configurados y la registra. */
    public function request(int $year, array $row, ?string $to = null, ?array $cc = null): RetentionCertificate
    {
        $cid = CurrentCompany::id();
        $to = trim((string) ($to ?: $row['email']));
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException("{$row['name']} no tiene un correo electrónico válido");
        }
        if (CompanyMailer::blocked($cid, $to)) {
            throw new RuntimeException("el correo {$to} está bloqueado");
        }
        $cc = array_values(array_filter(array_unique(array_map('trim', $cc ?? self::ccList())), fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL) && strcasecmp($e, $to) !== 0));
        $company = Company::query()->find($cid);
        $name = $company?->business_name ?: trim("{$company?->first_name} {$company?->last_name}");
        [$fromEmail, $fromName] = CompanyMailer::from($cid, $name);
        $s = CollectionAutomation::settings('certificados_retencion');

        CompanyMailer::mailer($cid)->to($to)->cc($cc)->send(new RetentionCertificateRequestMail($company, $year, $row, (string) $s['message'], $fromEmail, $fromName));

        $record = RetentionCertificate::query()->firstOrNew(['company_id' => $cid, 'year' => $year, 'contact_id' => $row['contact_id']]);
        $record->fill([
            'status' => $record->status === 'recibido' ? 'recibido' : 'solicitado', 'requested_at' => now(),
            'request_count' => (int) $record->request_count + 1, 'sent_to' => mb_substr(implode(', ', [$to, ...$cc]), 0, 500),
        ])->save();

        return $record;
    }

    /** @return list<string> correos en copia de la configuración de la empresa */
    public static function ccList(): array
    {
        $raw = (string) (CollectionAutomation::settings('certificados_retencion')['cc'] ?? '');

        return array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', $raw) ?: []), fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
    }
}
