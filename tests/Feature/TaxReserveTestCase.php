<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\TaxDeadline;
use App\Services\Taxes\TaxReserve;
use App\Support\CurrentCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Empresa, cuentas bancarias (operativa y reserva), ajustes y el escenario del spec para las pruebas de la reserva de impuestos. */
abstract class TaxReserveTestCase extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected int $reserve;

    protected int $operating;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 09:00:00');
        CurrentCompany::set(null);
        $this->company = Company::create(['nit' => '902001816', 'dv' => '1', 'business_name' => 'Empresa Prueba SAS', 'municipality_code' => '73001', 'department_code' => '73']);
        CurrentCompany::set($this->company->id);
        $this->setting('cumplimiento', ['iva_period' => 'Bimestral', 'withholding' => true, 'emails' => 'gerencia@jfm.test']);
        $this->operating = $this->bank('11200501', 'Bancolombia corriente');
        $this->reserve = $this->bank('11200502', 'Bancolombia ahorros reserva');
        $this->setting('reserva_impuestos', ['enabled' => true, 'accounts' => [$this->reserve], 'emails' => 'gerencia@jfm.test']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CurrentCompany::set(null);
        parent::tearDown();
    }

    /** El escenario del spec: IVA nov–dic, ReteIVA a favor, retención de diciembre y $3.000.000 en la reserva. */
    protected function scenario(): void
    {
        $this->ledger('2026-11-05', '24080501', 0, 3000000, 'FV-1-1');
        $this->ledger('2026-11-06', '24081001', 900000, 0, 'FC-1-1');
        $this->ledger('2026-12-03', '24080501', 0, 2500000, 'FV-1-2');
        $this->ledger('2026-12-04', '24081001', 500000, 0, 'FC-1-2');
        $this->ledger('2026-12-05', '13551701', 100000, 0, 'RC-1-1');
        $this->ledger('2026-12-06', '23652501', 0, 800000, 'FC-1-3');
        $this->ledger('2026-12-06', '23670101', 0, 300000, 'FC-1-3');
        $this->ledger('2026-12-07', '11200502', 3000000, 0, 'CC-1-1');
        $this->ledger('2026-12-07', '11200501', 0, 3000000, 'CC-1-1');
        $this->ledger('2026-12-31', '24080501', 5000000, 0, 'CC-998-1');
        $other = Company::create(['nit' => '800111222', 'dv' => '3', 'business_name' => 'Otra SAS', 'municipality_code' => '73001', 'department_code' => '73']);
        DB::table('ledger_lines')->insert(['company_id' => $other->id, 'date' => '2026-12-01', 'account_code' => '24080501', 'debit' => 0, 'credit' => 9999999, 'document' => 'FV-9-1', 'document_type' => 'FV']);
    }

    protected function ledger(string $date, string $account, float $debit, float $credit, string $document): void
    {
        $id = DB::table('accounts')->where('company_id', $this->company->id)->where('code', $account)->value('id');
        DB::table('ledger_lines')->insert(['company_id' => $this->company->id, 'date' => $date, 'account_code' => $account, 'account_id' => $id, 'debit' => $debit, 'credit' => $credit,
            'document' => $document, 'document_type' => substr($document, 0, 2)]);
    }

    protected function bank(string $code, string $name): int
    {
        $account = DB::table('accounts')->insertGetId(['company_id' => $this->company->id, 'code' => $code, 'name' => $name, 'level' => 5, 'nature' => 'debito', 'transactional' => true]);

        return DB::table('bank_accounts')->insertGetId(['company_id' => $this->company->id, 'account_id' => $account, 'name' => $name, 'kind' => 'banco', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function setting(string $key, array $value): void
    {
        DB::table('app_settings')->updateOrInsert(['company_id' => $this->company->id, 'key' => $key], ['value' => json_encode($value)]);
    }
}
