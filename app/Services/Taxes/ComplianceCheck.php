<?php

namespace App\Services\Taxes;

use App\Models\TaxDeadline;
use App\Support\CurrentCompany;
use Illuminate\Support\Facades\DB;

/**
 * Cuadre de un periodo antes de que lo haga la DIAN: lo facturado y recibido electrónicamente contra la contabilidad
 * y contra lo declarado. Las diferencias de más de TOLERANCE pesos se marcan para revisar.
 */
class ComplianceCheck
{
    public const TOLERANCE = 1000;

    /** @return array{from:string,to:string,rows:list<array>,unregistered:list<array>,unreconciled:list<array>,alerts:int} */
    public function period(string $from, string $to): array
    {
        $cid = CurrentCompany::id();
        $sales = DB::table('sales_documents')->where('company_id', $cid)->whereBetween('date', [$from, $to])->whereIn('type', ['FV', 'ND', 'NC'])
            ->whereNull('annulled_at')->selectRaw("sum(case when type = 'NC' then -1 else 1 end * subtotal) base, sum(case when type = 'NC' then -1 else 1 end * tax_total) tax, count(*) n")->first();
        // Comprobantes que solo trasladan saldo entre subcuentas (p. ej. el cierre de IVA): sus débitos y créditos en la cuenta se anulan.
        $transfers = fn (string $prefix) => DB::table('ledger_lines')->where('company_id', $cid)->whereBetween('date', [$from, $to])->where('account_code', 'like', "$prefix%")
            ->groupBy('document')->havingRaw('sum(debit) > 0 and sum(credit) > 0 and abs(sum(credit) - sum(debit)) < 1')->pluck('document');
        $ledger = fn (string $prefix, string $expr) => (float) DB::table('ledger_lines')->where('company_id', $cid)->whereBetween('date', [$from, $to])
            ->where('account_code', 'like', "$prefix%")->where('document', 'not like', 'CC-998-%')->whereNotIn('document', $transfers($prefix))
            ->selectRaw("coalesce($expr, 0) v")->value('v');
        $income = $ledger('41', 'sum(credit) - sum(debit)');
        [$vatOut, $vatIn] = $this->vat($cid, $from, $to, $transfers(config('exogena.iva')));
        $purchases = DB::table('purchase_documents')->where('company_id', $cid)->whereBetween('date', [$from, $to])->whereNull('annulled_at')
            ->selectRaw("sum(case when type = 'NC' then -1 else 1 end * tax_total) tax, count(*) n")->first();
        $inbox = DB::table('dian_inbox_documents')->where('company_id', $cid)->whereBetween('issue_date', [$from, $to])->whereIn('document_class', ['FC', 'DS']);
        $inboxCount = (clone $inbox)->count();
        $unregistered = (clone $inbox)->whereNull('purchase_document_id')->orderBy('issue_date')
            ->get(['issue_date', 'supplier_nit', 'supplier_name', 'number', 'total'])->map(fn ($d) => (array) $d)->all();

        $declared = TaxDeadline::query()->where('obligation', 'iva')->whereDate('period_from', '<=', $from)->whereDate('period_to', '>=', $to)
            ->whereNotNull('declared')->first()?->declared ?? [];
        $num = fn ($k) => isset($declared[$k]) && $declared[$k] !== '' ? (float) $declared[$k] : null;

        $rows = [
            $this->row('Ingresos facturados (base de facturas y notas)', (float) $sales->base, $income, $num('ingresos'), 'Contabilidad: cuentas 41. Si no cuadra, revisa comprobantes manuales a ingresos o facturas sin contabilizar.'),
            $this->row('IVA generado', (float) $sales->tax, $vatOut, $num('iva_generado'), 'Contabilidad: IVA de la cuenta 2408 que mueven las ventas (las notas crédito lo restan).'),
            $this->row('IVA descontable', (float) $purchases->tax, $vatIn, $num('iva_descontable'), 'Documentos: IVA de las compras registradas. Contabilidad: IVA de la cuenta 2408 que mueven las compras.'),
            ['concept' => 'Facturas de proveedores que ve la DIAN', 'documents' => $inboxCount, 'ledger' => $inboxCount - count($unregistered), 'declared' => null,
                'diff' => count($unregistered), 'ok' => ! $unregistered, 'note' => 'Documentos = recibidos en la Bandeja DIAN. Contabilidad = ya registrados como compra. La diferencia son facturas sin registrar: la DIAN sí las ve.'],
        ];

        $unreconciled = DB::table('bank_statement_lines')->join('bank_accounts', 'bank_accounts.id', '=', 'bank_statement_lines.bank_account_id')
            ->where('bank_statement_lines.company_id', $cid)->whereBetween('bank_statement_lines.date', [$from, $to])
            ->whereNull('bank_statement_lines.ledger_line_id')->whereNull('bank_statement_lines.journal_entry_id')
            ->groupBy('bank_accounts.name')->selectRaw('bank_accounts.name bank, count(*) n, sum(bank_statement_lines.amount) total')->get()->map(fn ($r) => (array) $r)->all();
        $statements = DB::table('bank_statements')->where('company_id', $cid)->where('period_to', '>=', $from)->where('period_from', '<=', $to)->count();

        return [
            'from' => $from, 'to' => $to, 'rows' => $rows, 'unregistered' => $unregistered, 'unreconciled' => $unreconciled, 'statements' => $statements,
            'declared' => (bool) $declared, 'alerts' => collect($rows)->where('ok', false)->count() + count($unreconciled) + ($statements ? 0 : 1),
        ];
    }

    /**
     * IVA según el documento que lo mueve: en ventas (facturas, notas débito y crédito) neto crédito = generado
     * (una nota crédito lo reduce); en compras neto débito = descontable; en comprobantes manuales, crédito = generado y débito = descontable.
     *
     * @return array{0: float, 1: float}
     */
    private function vat(int $cid, string $from, string $to, $transfers): array
    {
        $lines = fn () => DB::table('ledger_lines as l')->where('l.company_id', $cid)->whereBetween('l.date', [$from, $to])
            ->where('l.account_code', 'like', config('exogena.iva').'%')->where('l.document', 'not like', 'CC-998-%')->whereNotIn('l.document', $transfers);
        $sales = DB::table('sales_documents')->where('company_id', $cid)->select('name');
        $purchases = DB::table('purchase_documents')->where('company_id', $cid)->select('name');
        $out = (float) $lines()->whereIn('l.document', $sales)->selectRaw('coalesce(sum(l.credit) - sum(l.debit), 0) v')->value('v');
        $in = (float) $lines()->whereIn('l.document', $purchases)->selectRaw('coalesce(sum(l.debit) - sum(l.credit), 0) v')->value('v');
        $other = $lines()->whereNotIn('l.document', $sales)->whereNotIn('l.document', $purchases)->selectRaw('coalesce(sum(l.credit), 0) c, coalesce(sum(l.debit), 0) d')->first();

        return [$out + (float) $other->c, $in + (float) $other->d];
    }

    private function row(string $concept, float $docs, float $ledger, ?float $declared, string $note): array
    {
        $diff = $ledger - $docs;
        $declaredDiff = $declared === null ? 0 : $declared - $ledger;

        return ['concept' => $concept, 'documents' => round($docs), 'ledger' => round($ledger), 'declared' => $declared === null ? null : round($declared),
            'diff' => round(abs($diff) >= abs($declaredDiff) ? $diff : $declaredDiff), 'ok' => abs($diff) <= self::TOLERANCE && abs($declaredDiff) <= self::TOLERANCE, 'note' => $note];
    }
}
