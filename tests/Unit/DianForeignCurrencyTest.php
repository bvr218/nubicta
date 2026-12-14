<?php

namespace Tests\Unit;

use App\Services\Dian\DocumentMapper;
use PHPUnit\Framework\TestCase;

/** Res. DIAN 000165 de 2023, art. 66 (Anexo 1.9, regla FAD15): el XML de la factura va en pesos aunque se pacte en otra divisa. */
class DianForeignCurrencyTest extends TestCase
{
    private const RATE = 4012.37;

    /** Factura en USD como la arma DocumentMapper: 2 x 1.234,57 y 1 x 99,99 con IVA 19 % por línea. */
    private function usdInvoice(): array
    {
        $line = fn (string $code, float $qty, float $price, float $base, float $iva) => [
            'code' => $code, 'description' => 'Licencia', 'quantity' => $qty, 'price' => $price, 'discount' => 0.0, 'base' => $base,
            'taxes' => [['code' => '01', 'name' => 'IVA', 'percent' => 19.0, 'base' => $base, 'amount' => $iva]],
            'unit' => '94', 'scheme_id' => null, 'provider' => null, 'withholdings' => [],
        ];

        return [
            'currency' => 'USD', 'exchange_rate' => self::RATE, 'notes' => 'OC-7788',
            'lines' => [$line('A', 2, 1234.57, 2469.14, 469.14), $line('B', 1, 99.99, 99.99, 19.00)],
            'taxes' => [['code' => '01', 'name' => 'IVA', 'percent' => 19.0, 'base' => 2569.13, 'amount' => 488.14]],
            'withholdings' => [],
            'totals' => ['line_extension' => 2569.13, 'tax_exclusive' => 2569.13, 'tax_inclusive' => 3057.27, 'payable' => 3057.27],
        ];
    }

    public function test_foreign_currency_invoice_is_converted_to_pesos(): void
    {
        $d = DocumentMapper::inPesos($this->usdInvoice());

        $this->assertSame('COP', $d['currency']);
        $this->assertSame(1.0, $d['exchange_rate']);
        $this->assertEqualsWithDelta(round(2469.14 * self::RATE, 2), $d['lines'][0]['base'], 0.001);
        $this->assertEqualsWithDelta(round(2569.13 * self::RATE, 2), $d['totals']['line_extension'], 0.02);
        // El IVA se recalcula en pesos por línea: cada valor = base x 19 %, y el total cuadra con la suma.
        foreach ($d['lines'] as $l) {
            $this->assertEqualsWithDelta(round($l['base'] * 0.19, 2), $l['taxes'][0]['amount'], 0.001);
        }
        $this->assertEqualsWithDelta($d['totals']['line_extension'] + $d['taxes'][0]['amount'], $d['totals']['payable'], 0.001);
        $this->assertEqualsWithDelta(round(3057.27 * self::RATE, 2), $d['totals']['payable'], 50.0, 'Solo difiere por el redondeo del IVA en dólares');
        $this->assertStringContainsString('OC-7788', $d['notes']);
        $this->assertStringContainsString('pactado en USD a una tasa de cambio de 4.012,37', $d['notes']);
    }

    public function test_peso_invoice_is_untouched(): void
    {
        $d = $this->usdInvoice();
        $d['currency'] = 'COP';
        $d['exchange_rate'] = 1;

        $this->assertSame($d, DocumentMapper::inPesos($d));
    }

    public function test_line_price_times_quantity_matches_the_converted_base(): void
    {
        $d = DocumentMapper::inPesos($this->usdInvoice());

        foreach ($d['lines'] as $l) {
            $this->assertEqualsWithDelta($l['base'], round($l['quantity'] * $l['price'] - $l['discount'], 2), 0.01 * $l['quantity']);
        }
    }
}
