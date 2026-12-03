<?php

namespace App\Services\Accounting;

use App\Support\CurrentCompany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Margen por producto y flujo de caja proyectado. */
class FinanceReports
{
    /** @return list<array{code:string,name:string,units:float,sales:float,cost:float,margin:float,pct:?float,no_cost:bool}> */
    public function margins(string $from, string $to): array
    {
        $rows = DB::table('sales_document_items as i')->join('sales_documents as d', 'd.id', '=', 'i.sales_document_id')
            ->leftJoin('products as p', 'p.id', '=', 'i.product_id')
            ->where('d.company_id', CurrentCompany::id())->whereBetween('d.date', [$from, $to])->whereIn('d.type', ['FV', 'ND', 'NC'])->whereNull('d.annulled_at')
            ->groupByRaw('i.product_id, p.code, p.name, case when i.product_id is null then i.description end')
            ->selectRaw("i.product_id, p.code, coalesce(p.name, max(i.description)) name,
                sum(case when d.type = 'NC' then -1 else 1 end * i.quantity) units,
                sum(case when d.type = 'NC' then -1 else 1 end * i.subtotal) sales,
                sum(case when d.type = 'NC' then -1 else 1 end * i.quantity * coalesce(i.unit_cost, 0)) cost,
                sum(case when i.unit_cost is null or i.unit_cost = 0 then 1 else 0 end) no_cost")
            ->get();

        return $rows->map(function ($r) {
            $sales = (float) $r->sales;
            $cost = (float) $r->cost;

            return ['code' => (string) ($r->code ?? ''), 'name' => (string) $r->name, 'units' => (float) $r->units, 'sales' => round($sales), 'cost' => round($cost),
                'margin' => round($sales - $cost), 'pct' => $sales > 0 && ! $r->no_cost ? round(($sales - $cost) / $sales * 100, 1) : null, 'no_cost' => (bool) $r->no_cost];
        })->sortByDesc('sales')->values()->all();
    }

    /**
     * Flujo de caja de las próximas $weeks semanas: saldo de caja y bancos (cuentas 11) más lo que se espera cobrar
     * (facturas con saldo, por fecha de vencimiento) menos lo que se debe pagar (compras con saldo). Lo vencido va a la primera semana.
     *
     * @return array{opening:float,rows:list<array>,overdue_in:float,overdue_out:float}
     */
    public function cashFlow(int $weeks = 8, ?Carbon $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $cid = CurrentCompany::id();
        $opening = (float) DB::table('ledger_lines')->where('company_id', $cid)->where('date', '<=', $today->toDateString())
            ->where(fn ($q) => $q->where('account_code', 'like', '1105%')->orWhere('account_code', 'like', '1110%')->orWhere('account_code', 'like', '1120%'))
            ->selectRaw('coalesce(sum(debit) - sum(credit), 0) v')->value('v');
        $open = fn (string $table, array $types) => DB::table($table)->where('company_id', $cid)->whereIn('type', $types)->whereNull('annulled_at')
            ->where('balance', '>', 0.5)->get(['due_date', 'date', 'balance']);
        $in = $open('sales_documents', ['FV', 'ND']);
        $out = $open('purchase_documents', ['FC', 'DS', 'ND']);
        $start = $today->copy()->startOfWeek();
        $bucket = function ($docs) use ($start, $weeks, $today) {
            $b = array_fill(0, $weeks, 0.0);
            $overdue = 0.0;
            foreach ($docs as $d) {
                $due = Carbon::parse($d->due_date ?? $d->date);
                $i = max(0, intdiv((int) $start->diffInDays($due, false), 7));
                if ($due->lt($today)) {
                    $overdue += (float) $d->balance;
                }
                if ($i < $weeks) {
                    $b[$i] += (float) $d->balance;
                }
            }

            return [$b, $overdue];
        };
        [$inB, $overIn] = $bucket($in);
        [$outB, $overOut] = $bucket($out);
        $rows = [];
        $balance = $opening;
        for ($i = 0; $i < $weeks; $i++) {
            $from = $start->copy()->addWeeks($i);
            $balance += $inB[$i] - $outB[$i];
            $rows[] = ['week' => $from->format('d/m').' – '.$from->copy()->addDays(6)->format('d/m'), 'in' => round($inB[$i]), 'out' => round($outB[$i]),
                'net' => round($inB[$i] - $outB[$i]), 'balance' => round($balance)];
        }

        return ['opening' => round($opening), 'rows' => $rows, 'overdue_in' => round($overIn), 'overdue_out' => round($overOut)];
    }
}
