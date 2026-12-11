<?php

namespace Tests\Feature;

use App\Models\TaxDeadline;
use App\Services\Taxes\TaxReserve;

class TaxReserveTest extends TaxReserveTestCase
{
    public function test_owes_vat_and_withholding_against_reserve(): void
    {
        $this->scenario();
        $s = app(TaxReserve::class)->summary();
        $o = collect($s['obligations'])->keyBy('key');

        $this->assertEquals(4000000, $o['iva']['owed'], '5.500.000 generado − 1.400.000 descontable − 100.000 ReteIVA a favor');
        $this->assertEquals(1100000, $o['retencion']['owed']);
        $this->assertEquals(5100000, $s['total']);
        $this->assertEquals(3000000, $s['reserve']);
        $this->assertEquals(2100000, $s['missing']);
        $this->assertSame(['2026-11', '2026-12'], array_column($s['vat_months'], 'month'));
        $this->assertEquals([3000000, 2500000], array_column($s['vat_months'], 'generated'));
        $this->assertEquals([2100000, 4100000], array_column($s['vat_months'], 'cumulative'));
        $this->assertEquals(round(4100000 / 40 * 61), round($s['vat_projection']), 'nov 1–dic 10 = 40 de 61 días');
        $this->assertSame(['from' => '2026-11-01', 'to' => '2026-12-31'], $s['vat_period']);
        $this->assertEquals(['23652501' => 800000, '23670101' => 300000], array_column($s['withholding_detail'], 'value', 'account_code'));
        $this->assertSame('2026-12-07', $s['last_bank_date']);
        $this->assertNotNull($o['iva']['due_date']);
        $this->assertSame('2027-01', substr($o['iva']['due_date'], 0, 7), 'IVA nov–dic vence en enero');
        $this->assertSame([['id' => $this->reserve, 'name' => 'Bancolombia ahorros reserva', 'balance' => 3000000.0]], $s['reserve_accounts']);
    }

    public function test_vat_credit_balance_does_not_offset_withholding(): void
    {
        $this->ledger('2026-12-03', '24080501', 0, 400000, 'FV-1-2');
        $this->ledger('2026-12-04', '24081001', 900000, 0, 'FC-1-2');
        $this->ledger('2026-12-06', '23652501', 0, 800000, 'FC-1-2');
        $s = app(TaxReserve::class)->summary();
        $o = collect($s['obligations'])->keyBy('key');

        $this->assertEquals(0, $o['iva']['owed']);
        $this->assertEquals(500000, $o['iva']['credit_balance']);
        $this->assertEquals(800000, $s['total']);
        $this->assertEquals(800000, $s['missing']);
    }

    public function test_not_vat_responsible_shows_only_withholding(): void
    {
        $this->setting('cumplimiento', ['iva_period' => 'No responsable', 'withholding' => true]);
        $this->scenario();
        $s = app(TaxReserve::class)->summary();

        $this->assertSame(['retencion'], array_column($s['obligations'], 'key'));
        $this->assertSame([], $s['vat_months']);
        $this->assertNull($s['vat_projection']);
        $this->assertEquals(1100000, $s['total']);
    }

    public function test_without_reserve_accounts_reserve_is_zero(): void
    {
        $this->setting('reserva_impuestos', ['enabled' => true, 'accounts' => [], 'emails' => '']);
        $this->scenario();
        $s = app(TaxReserve::class)->summary();

        $this->assertEquals(0, $s['reserve']);
        $this->assertSame([], $s['reserve_accounts']);
        $this->assertEquals(5100000, $s['missing']);
        $this->assertSame(['gerencia@jfm.test'], app(TaxReserve::class)->settings()['emails'], 'Sin correos propios usa los de cumplimiento');
    }

    public function test_reserve_above_owed_means_nothing_to_separate(): void
    {
        $this->scenario();
        $this->ledger('2026-12-08', '11200502', 5000000, 0, 'CC-1-2');
        $s = app(TaxReserve::class)->summary();

        $this->assertEquals(8000000, $s['reserve']);
        $this->assertEquals(0, $s['missing']);
        $this->assertFalse($s['urgent']);
    }

    public function test_urgent_when_missing_and_deadline_within_ten_days(): void
    {
        $this->scenario();
        TaxDeadline::query()->create(['obligation' => 'retencion', 'label' => 'Retención en la fuente noviembre 2026', 'period_from' => '2026-11-01',
            'period_to' => '2026-11-30', 'due_date' => '2026-12-15', 'generated' => true]);
        $s = app(TaxReserve::class)->summary();
        $this->assertTrue($s['urgent']);
        $this->assertSame(5, collect($s['obligations'])->keyBy('key')['retencion']['days_left']);

        $this->ledger('2026-12-08', '11200502', 5000000, 0, 'CC-1-2');
        $this->assertFalse(app(TaxReserve::class)->summary()['urgent']);
    }

    public function test_overdue_unpaid_period_is_urgent(): void
    {
        $this->scenario();
        TaxDeadline::query()->create(['obligation' => 'iva', 'label' => 'IVA septiembre–octubre 2026', 'period_from' => '2026-09-01',
            'period_to' => '2026-10-31', 'due_date' => '2026-11-20', 'generated' => true, 'status' => 'pendiente']);
        $this->ledger('2026-12-08', '11200502', 1000000, 0, 'CC-1-2');
        $s = app(TaxReserve::class)->summary();
        $iva = collect($s['obligations'])->keyBy('key')['iva'];

        $this->assertSame('2026-11-20', $iva['due_date'], 'Un periodo vencido y no pagado manda sobre el siguiente');
        $this->assertSame(-20, $iva['days_left']);
        $this->assertTrue($s['urgent']);
    }

    public function test_paid_deadline_is_not_urgent(): void
    {
        $this->scenario();
        TaxDeadline::query()->create(['obligation' => 'retencion', 'label' => 'Retención en la fuente noviembre 2026', 'period_from' => '2026-11-01',
            'period_to' => '2026-11-30', 'due_date' => '2026-12-15', 'generated' => true, 'status' => 'pagada']);
        TaxDeadline::query()->create(['obligation' => 'retencion', 'label' => 'Retención en la fuente diciembre 2026', 'period_from' => '2026-12-01',
            'period_to' => '2026-12-31', 'due_date' => '2027-01-20', 'generated' => true]);
        TaxDeadline::query()->create(['obligation' => 'iva', 'label' => 'IVA noviembre–diciembre 2026', 'period_from' => '2026-11-01',
            'period_to' => '2026-12-31', 'due_date' => '2027-01-22', 'generated' => true]);
        $s = app(TaxReserve::class)->summary();

        $this->assertSame('2027-01-20', collect($s['obligations'])->keyBy('key')['retencion']['due_date']);
        $this->assertFalse($s['urgent']);
    }
}
