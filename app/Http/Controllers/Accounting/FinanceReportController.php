<?php

namespace App\Http\Controllers\Accounting;

use App\Exports\ArrayExport;
use App\Http\Controllers\Controller;
use App\Services\Accounting\FinanceReports;
use App\Services\Sales\CollectionAutomation;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Contabilidad > Margen por producto y Flujo de caja proyectado. */
class FinanceReportController extends Controller
{
    private const BACK = '/contabilidad/mas-procesos';

    public function margins(Request $request, FinanceReports $reports)
    {
        $from = $request->input('desde') ?: now()->startOfMonth()->toDateString();
        $to = $request->input('hasta') ?: now()->toDateString();
        $min = (float) CollectionAutomation::settings('cumplimiento')['min_margin'];
        $data = $reports->margins($from, $to);
        $head = ['Código', 'Producto', 'Unidades', 'Ventas (sin IVA)', 'Costo', 'Margen', 'Margen %'];
        $rows = array_map(fn ($r) => [$r['code'], $r['name'], $r['units'], $r['sales'], $r['cost'], $r['margin'], $r['pct'] === null ? 'Sin costo' : $r['pct'].' %'], $data);
        if ($request->boolean('excel')) {
            return ArrayExport::download("margen_productos_{$from}_{$to}.xlsx", $head, $rows, 'Margen');
        }
        $low = array_keys(array_filter($data, fn ($r) => $r['pct'] !== null && $r['pct'] < $min));
        $sales = array_sum(array_column($data, 'sales'));
        $cost = array_sum(array_column($data, 'cost'));

        return Inertia::render('SimpleForm', [
            'page' => [
                'title' => 'Margen por producto', 'back' => self::BACK, 'action' => '/contabilidad/margen-productos', 'method' => 'get', 'submit' => 'Consultar',
                'info' => "Ventas sin IVA menos el costo promedio de cada producto vendido (facturas y notas débito, menos notas crédito). En rojo, los productos por debajo del margen mínimo ($min %); se cambia en Configuración > Cumplimiento tributario. \"Sin costo\" significa que el producto no tenía costo al venderse: revisa su inventario.",
                'fields' => [['name' => 'desde', 'label' => 'Desde', 'type' => 'date', 'required' => true], ['name' => 'hasta', 'label' => 'Hasta', 'type' => 'date', 'required' => true]],
                'links' => [['label' => 'Descargar Excel', 'href' => '/contabilidad/margen-productos?'.http_build_query(['desde' => $from, 'hasta' => $to, 'excel' => 1])]],
            ],
            'initial' => ['desde' => $from, 'hasta' => $to],
            'preview' => [
                'title' => count($data).' productos · margen total '.($sales > 0 ? round(($sales - $cost) / $sales * 100, 1) : 0).' %',
                'text' => count($low).' productos por debajo del '.$min.' %.', 'columns' => $head, 'rows' => $rows, 'money' => [3, 4, 5], 'warn' => $low,
                'totals' => ['Total', '', '', $sales, $cost, $sales - $cost, ''],
            ],
        ]);
    }

    public function cashFlow(Request $request, FinanceReports $reports)
    {
        $weeks = max(2, min(26, (int) $request->input('semanas', 8)));
        $f = $reports->cashFlow($weeks);
        $head = ['Semana', 'Cobros esperados', 'Pagos esperados', 'Neto', 'Saldo proyectado'];
        $rows = array_map(fn ($r) => [$r['week'], $r['in'], $r['out'], $r['net'], $r['balance']], $f['rows']);
        if ($request->boolean('excel')) {
            return ArrayExport::download('flujo_caja.xlsx', $head, $rows, 'Flujo de caja');
        }

        return Inertia::render('SimpleForm', [
            'page' => [
                'title' => 'Flujo de caja proyectado', 'back' => self::BACK, 'action' => '/contabilidad/flujo-caja', 'method' => 'get', 'submit' => 'Consultar',
                'info' => 'Parte del saldo de hoy en caja y bancos (cuentas 1105, 1110 y 1120), suma las facturas de venta con saldo según su vencimiento y resta las compras con saldo por pagar. Lo vencido se cuenta en la primera semana. Solo es tan bueno como la contabilidad al día y la conciliación bancaria.',
                'fields' => [['name' => 'semanas', 'label' => 'Semanas', 'type' => 'number', 'required' => true]],
                'links' => [['label' => 'Descargar Excel', 'href' => "/contabilidad/flujo-caja?semanas=$weeks&excel=1"]],
            ],
            'initial' => ['semanas' => $weeks],
            'preview' => [
                'title' => 'Saldo hoy en caja y bancos: $'.number_format($f['opening'], 0, ',', '.'),
                'text' => 'Vencido por cobrar: $'.number_format($f['overdue_in'], 0, ',', '.').' · vencido por pagar: $'.number_format($f['overdue_out'], 0, ',', '.').' (incluidos en la primera semana).',
                'columns' => $head, 'rows' => $rows, 'money' => [1, 2, 3, 4],
                'warn' => array_keys(array_filter($f['rows'], fn ($r) => $r['balance'] < 0)),
            ],
        ]);
    }
}
