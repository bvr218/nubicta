<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\Receipt;
use App\Models\SalesDocument;
use App\Models\TaxDeadline;
use App\Models\User;
use App\Services\Accounting\ExogenousReport;
use App\Services\Accounting\FinanceReports;
use App\Services\Dian\RadianAuto;
use App\Services\Taxes\ComplianceCheck;
use App\Services\Taxes\TaxAlerts;
use App\Services\Taxes\TaxCalendar;
use App\Support\CurrentCompany;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ComplianceTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::set(null);
        $this->company = Company::create(['nit' => '900123456', 'dv' => '1', 'business_name' => 'Empresa Prueba SAS', 'municipality_code' => '73001', 'department_code' => '73']);
        CurrentCompany::set($this->company->id);
    }

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        parent::tearDown();
    }

    public function test_business_day_rule_matches_published_dian_dates(): void
    {
        // Comunicado DIAN 128 de 2025: IVA nov–dic 2026 vence del 13 al 26 de enero de 2027.
        $this->assertSame('2027-01-13', TaxCalendar::businessDay(2027, 1, TaxCalendar::slot(1))->toDateString());
        $this->assertSame('2027-01-20', TaxCalendar::businessDay(2027, 1, TaxCalendar::slot(6))->toDateString());
        $this->assertSame('2027-01-26', TaxCalendar::businessDay(2027, 1, TaxCalendar::slot(0))->toDateString());
        // Renta personas jurídicas 2026: 12 al 26 de mayo (festivo de la Ascensión el 18).
        $this->assertSame('2026-05-12', TaxCalendar::businessDay(2026, 5, TaxCalendar::slot(1))->toDateString());
        $this->assertSame('2026-05-26', TaxCalendar::businessDay(2026, 5, TaxCalendar::slot(0))->toDateString());
        $this->assertSame('2026-04-05', TaxCalendar::easter(2026)->toDateString());
        $this->assertArrayHasKey('2026-12-08', TaxCalendar::holidays(2026));
    }

    public function test_generates_deadlines_once_from_the_nit_digit(): void
    {
        $calendar = app(TaxCalendar::class);
        $n = $calendar->generate(Carbon::parse('2026-12-03'));
        $this->assertGreaterThan(10, $n);
        $this->assertSame('2027-01-20', TaxDeadline::query()->where('label', 'IVA noviembre–diciembre 2026')->first()->due_date->toDateString());
        $this->assertSame('2026-12-17', TaxDeadline::query()->where('label', 'Retención en la fuente noviembre 2026')->first()->due_date->toDateString());
        $this->assertFalse(TaxDeadline::query()->where('label', 'IVA septiembre–octubre 2026')->exists(), 'no crea vencimientos ya pasados');
        $this->assertTrue(TaxDeadline::query()->where('label', 'Renta año gravable 2026 – declaración y primera cuota')->exists());

        TaxDeadline::query()->where('label', 'IVA noviembre–diciembre 2026')->update(['due_date' => '2027-01-21', 'confirmed' => true]);
        $this->assertSame(0, $calendar->generate(Carbon::parse('2026-12-03')));
        $this->assertSame('2027-01-21', TaxDeadline::query()->where('label', 'IVA noviembre–diciembre 2026')->first()->due_date->toDateString(), 'no pisa lo que el usuario confirmó');
    }

    public function test_period_check_flags_differences_and_unregistered_supplier_invoices(): void
    {
        $contact = $this->contact('800000002', 'Cliente Uno SAS');
        SalesDocument::withoutGlobalScopes()->forceCreate(['company_id' => $this->company->id, 'type' => 'FV', 'number' => 1, 'name' => 'FV-1-1', 'date' => '2026-11-10',
            'contact_id' => $contact->id, 'subtotal' => 1000000, 'tax_total' => 190000, 'total' => 1190000, 'balance' => 0]);
        $this->ledger('2026-11-10', '413524', 0, 1000000, $contact->id, 'FV-1-1');
        $this->ledger('2026-11-10', '240805', 0, 190000, $contact->id, 'FV-1-1');
        // Nota crédito de venta: resta IVA generado con un débito a 2408; no es IVA descontable.
        SalesDocument::withoutGlobalScopes()->forceCreate(['company_id' => $this->company->id, 'type' => 'NC', 'number' => 1, 'name' => 'NC-1-1', 'date' => '2026-11-15',
            'contact_id' => $contact->id, 'subtotal' => 100000, 'tax_total' => 19000, 'total' => 119000, 'balance' => 0]);
        $this->ledger('2026-11-15', '413524', 100000, 0, $contact->id, 'NC-1-1');
        $this->ledger('2026-11-15', '240805', 19000, 0, $contact->id, 'NC-1-1');
        DB::table('dian_inbox_documents')->insert(['company_id' => $this->company->id, 'cufe' => str_repeat('a', 96), 'kind' => 'Factura', 'document_class' => 'FC', 'number' => 'FE77',
            'issue_date' => '2026-11-12', 'supplier_nit' => '900111222', 'supplier_name' => 'Proveedor SAS', 'total' => 595000, 'status' => 'Pendiente', 'xml_path' => 'x.xml', 'created_at' => now(), 'updated_at' => now()]);

        // Cierre de IVA: traslada el saldo entre subcuentas de 2408 en un solo comprobante; no debe contar como IVA.
        DB::table('ledger_lines')->insert([
            ['company_id' => $this->company->id, 'date' => '2026-11-30', 'account_code' => '240805', 'debit' => 190000, 'credit' => 0, 'contact_id' => null, 'document' => 'CC-5-1', 'document_type' => 'CC'],
            ['company_id' => $this->company->id, 'date' => '2026-11-30', 'account_code' => '240895', 'debit' => 0, 'credit' => 190000, 'contact_id' => null, 'document' => 'CC-5-1', 'document_type' => 'CC'],
        ]);
        $r = app(ComplianceCheck::class)->period('2026-11-01', '2026-11-30');
        $this->assertTrue($r['rows'][0]['ok']);
        $this->assertTrue($r['rows'][1]['ok']);
        $this->assertEquals(171000, $r['rows'][1]['ledger']);
        $this->assertEquals(0, $r['rows'][2]['ledger'], 'la nota crédito de venta no es IVA descontable');
        $this->assertFalse($r['rows'][3]['ok']);
        $this->assertCount(1, $r['unregistered']);

        TaxDeadline::create(['obligation' => 'iva', 'label' => 'IVA noviembre–diciembre 2026', 'period_from' => '2026-11-01', 'period_to' => '2026-12-31', 'due_date' => '2027-01-20',
            'declared' => ['iva_generado' => 131000]]);
        $r = app(ComplianceCheck::class)->period('2026-11-01', '2026-11-30');
        $this->assertFalse($r['rows'][1]['ok'], 'lo declarado no coincide con la contabilidad');
        $this->assertEquals(-40000, $r['rows'][1]['diff']);
    }

    public function test_period_check_uses_historical_line_vat_and_fallbacks(): void
    {
        $contact = $this->contact('800000004', 'Proveedor y cliente');
        $otherCompany = Company::create(['nit' => '900123457', 'dv' => '1', 'business_name' => 'Otra Empresa SAS', 'municipality_code' => '73001', 'department_code' => '73']);
        $catalogTax = DB::table('taxes')->insertGetId(['company_id' => $this->company->id, 'name' => 'Impuesto actual', 'type' => 'Impoconsumo']);

        foreach (['sales', 'purchase'] as $side) {
            $document = function (string $type, string $name, float $total, array $extra = []) use ($side, $contact): int {
                return DB::table("{$side}_documents")->insertGetId(array_merge([
                    'company_id' => $this->company->id, 'type' => $type, 'number' => 1, 'name' => $name, 'date' => '2026-11-10',
                    'contact_id' => $contact->id, 'tax_total' => $total,
                ], $extra));
            };
            $item = function (int $documentId, float $total, array $taxes = []) use ($side): void {
                $itemId = DB::table("{$side}_document_items")->insertGetId([
                    "{$side}_document_id" => $documentId, 'description' => 'Detalle', 'quantity' => 1, 'price' => 100000, 'tax_total' => $total,
                ]);
                foreach ($taxes as [$type, $value, $taxId]) {
                    DB::table("{$side}_document_item_taxes")->insert([
                        "{$side}_document_item_id" => $itemId, 'tax_id' => $taxId, 'name' => $type, 'type' => $type, 'value' => $value,
                    ]);
                }
            };

            $main = $document($side === 'sales' ? 'FV' : 'FC', "$side-main", 999999);
            $item($main, 130000, [['IVA', 55000, $catalogTax], ['IVA', 55000, null], ['Impoconsumo', 20000, null], ['ReteIVA', 5000, null]]);
            $item($main, 30000);
            $item($main, 50000, [['Impoconsumo', 50000, null]]);
            $item($main, 20000, [['ReteIVA', 20000, null]]);
            $document($side === 'sales' ? 'FV' : 'FC', "$side-no-items", 7000);
            $noDetail = $document($side === 'sales' ? 'FV' : 'FC', "$side-no-detail", 999999);
            $item($noDetail, 8000);
            $credit = $document('NC', "$side-credit", 2000);
            $item($credit, 3000, [['IVA', 2000, null], ['Impoconsumo', 1000, null]]);
            $document('ND', "$side-debit", 3000);
            $adjustment = $document($side === 'sales' ? 'CT' : 'NA', "$side-adjustment", 999999);
            $item($adjustment, 4000, [['IVA', 4000, null]]);
            $document($side === 'sales' ? 'FV' : 'FC', "$side-annulled", 999999, ['annulled_at' => '2026-11-11 00:00:00']);
            $document($side === 'sales' ? 'FV' : 'FC', "$side-other-period", 999999, ['date' => '2026-12-01']);
            $document($side === 'sales' ? 'FV' : 'FC', "$side-other-company", 999999, ['company_id' => $otherCompany->id]);
        }

        $this->ledger('2026-11-10', '240805', 0, 156000, $contact->id, 'sales-main');
        $this->ledger('2026-11-10', '240805', 152000, 0, $contact->id, 'purchase-main');
        $r = app(ComplianceCheck::class)->period('2026-11-01', '2026-11-30');

        $this->assertEquals(156000, $r['rows'][1]['documents']);
        $this->assertEquals(156000, $r['rows'][1]['ledger']);
        $this->assertTrue($r['rows'][1]['ok']);
        $this->assertEquals(152000, $r['rows'][2]['documents']);
        $this->assertEquals(152000, $r['rows'][2]['ledger']);
        $this->assertTrue($r['rows'][2]['ok']);
    }

    public function test_excluded_journal_and_payment_only_affect_the_period_check_and_can_be_restored(): void
    {
        $this->seed(RolesSeeder::class);
        $user = User::factory()->create(['company_id' => $this->company->id]);
        $user->assignRole('Contador');
        $contact = $this->contact('800000005', 'DIAN');
        $journal = JournalEntry::create(['company_id' => $this->company->id, 'name' => 'CC-6-10', 'date' => '2026-03-30', 'observations' => 'Saldo a favor', 'debit' => 19000, 'credit' => 19000, 'status' => 'posted']);
        $receipt = Receipt::create(['company_id' => $this->company->id, 'type' => 'RP', 'number' => 20, 'name' => 'RP-1-20', 'date' => '2026-04-15', 'contact_id' => $contact->id, 'total' => 7000, 'observations' => 'Pago IVA', 'status' => 'issued']);
        $this->ledger('2026-03-30', '240805', 0, 19000, $contact->id, $journal->name);
        $this->ledger('2026-03-30', '413524', 0, 5000, $contact->id, $journal->name);
        $this->ledger('2026-04-15', '24089001', 7000, 0, $contact->id, $receipt->name);
        $this->ledger('2026-04-15', '111005', 0, 7000, $contact->id, $receipt->name);
        $check = app(ComplianceCheck::class);
        $before = $check->period('2026-03-01', '2026-04-30');
        $this->assertEquals([5000, 19000, 7000], array_column(array_slice($before['rows'], 0, 3), 'ledger'));

        $this->actingAs($user)->getJson('/contabilidad/cumplimiento/buscar-comprobantes?q=20')
            ->assertOk()->assertJsonFragment(['name' => 'RP-1-20', 'kind' => 'receipt']);
        $this->actingAs($user)->post('/contabilidad/cumplimiento/excluidos', ['kind' => 'journal', 'id' => $journal->id])->assertRedirect();
        $this->actingAs($user)->post('/contabilidad/cumplimiento/excluidos', ['kind' => 'receipt', 'id' => $receipt->id])->assertRedirect();
        $this->actingAs($user)->post('/contabilidad/cumplimiento/excluidos', ['kind' => 'journal', 'id' => $journal->id])->assertSessionHasErrors('document');

        $after = $check->period('2026-03-01', '2026-04-30');
        $this->assertEquals([0, 0, 0], array_column(array_slice($after['rows'], 0, 3), 'ledger'));
        $this->assertDatabaseCount('ledger_lines', 4);
        $this->actingAs($user)->get('/contabilidad/cumplimiento?desde=2026-03-01&hasta=2026-04-30')->assertOk()
            ->assertInertia(fn ($p) => $p->has('excludedDocuments', 2)->where('excludedDocuments.0.name', 'CC-6-10')
                ->where('excludedDocuments.0.observations', 'Saldo a favor')->where('excludedDocuments.1.name', 'RP-1-20')
                ->where('excludedDocuments.1.debit', 7000)->where('excludedDocuments.1.credit', 7000));

        $id = DB::table('compliance_excluded_documents')->where('document', $receipt->name)->value('id');
        $this->actingAs($user)->delete("/contabilidad/cumplimiento/excluidos/$id")->assertRedirect();
        $this->assertEquals(7000, $check->period('2026-04-01', '2026-04-30')['rows'][2]['ledger']);
    }

    public function test_exclusions_are_scoped_to_the_current_company(): void
    {
        $this->seed(RolesSeeder::class);
        $user = User::factory()->create(['company_id' => $this->company->id]);
        $user->assignRole('Contador');
        $other = Company::create(['nit' => '900123457', 'dv' => '1', 'business_name' => 'Otra Empresa SAS', 'municipality_code' => '73001', 'department_code' => '73']);
        $entry = JournalEntry::withoutGlobalScopes()->create(['company_id' => $other->id, 'name' => 'CC-6-99', 'date' => '2026-03-30', 'status' => 'posted']);
        $id = DB::table('compliance_excluded_documents')->insertGetId(['company_id' => $other->id, 'document' => $entry->name, 'kind' => 'journal']);
        $this->ledger('2026-03-30', '240805', 0, 9000, null, $entry->name);

        $this->actingAs($user)->getJson('/contabilidad/cumplimiento/buscar-comprobantes?q=99')->assertOk()->assertExactJson([]);
        $this->actingAs($user)->post('/contabilidad/cumplimiento/excluidos', ['kind' => 'journal', 'id' => $entry->id])->assertNotFound();
        $this->actingAs($user)->delete("/contabilidad/cumplimiento/excluidos/$id")->assertNotFound();
        $this->assertEquals(9000, app(ComplianceCheck::class)->period('2026-03-01', '2026-03-31')['rows'][1]['ledger']);
    }

    public function test_exogenous_1010_partners_and_margin_report(): void
    {
        $a = $this->contact('10000001', 'Socio Uno', 'natural');
        $b = $this->contact('10000002', 'Socia Dos', 'natural');
        $this->ledger('2026-01-15', '310505', 0, 5000000, $a->id);
        $this->ledger('2026-01-15', '310505', 0, 5000000, $b->id);
        [$head, $rows] = app(ExogenousReport::class)->build('1010', 2026);
        $this->assertCount(2, $rows);
        $this->assertSame(5000000.0, (float) $rows[0][12]);
        $this->assertSame(50, $rows[0][13]);

        $doc = SalesDocument::withoutGlobalScopes()->forceCreate(['company_id' => $this->company->id, 'type' => 'FV', 'number' => 2, 'name' => 'FV-1-2', 'date' => '2026-11-20',
            'contact_id' => $a->id, 'subtotal' => 1100000, 'total' => 1100000]);
        DB::table('sales_document_items')->insert([
            ['sales_document_id' => $doc->id, 'description' => 'Portátil', 'quantity' => 1, 'price' => 1000000, 'subtotal' => 1000000, 'unit_cost' => 950000],
            ['sales_document_id' => $doc->id, 'description' => 'Instalación', 'quantity' => 1, 'price' => 100000, 'subtotal' => 100000, 'unit_cost' => 0],
        ]);
        $m = collect(app(FinanceReports::class)->margins('2026-11-01', '2026-11-30'))->keyBy('name');
        $this->assertEquals(5.0, $m['Portátil']['pct']);
        $this->assertNull($m['Instalación']['pct'], 'sin costo no inventa margen');
    }

    public function test_cash_flow_and_radian_auto_is_off_by_default(): void
    {
        $c = $this->contact('800000003', 'Cliente Dos');
        $this->ledger('2026-12-01', '111005', 2000000, 0, null);
        SalesDocument::withoutGlobalScopes()->forceCreate(['company_id' => $this->company->id, 'type' => 'FV', 'number' => 3, 'name' => 'FV-1-3', 'date' => '2026-11-01',
            'due_date' => '2026-11-30', 'contact_id' => $c->id, 'subtotal' => 500000, 'total' => 500000, 'balance' => 500000]);
        $f = app(FinanceReports::class)->cashFlow(4, Carbon::parse('2026-12-03'));
        $this->assertEquals(2000000, $f['opening']);
        $this->assertEquals(500000, $f['overdue_in']);
        $this->assertEquals(2500000, $f['rows'][0]['balance']);

        $this->assertSame(['sent' => 0, 'skipped' => 0, 'errors' => []], app(RadianAuto::class)->run());
        $r = app(TaxAlerts::class)->run(Carbon::parse('2026-12-03'), true);
        $this->assertSame('No hay correos configurados para las alertas.', $r['error']);
    }

    public function test_compliance_page_renders_for_accountants(): void
    {
        $this->seed(RolesSeeder::class);
        $user = User::factory()->create(['company_id' => $this->company->id]);
        $user->assignRole('Contador');
        $this->actingAs($user)->get('/contabilidad/cumplimiento')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Accounting/Compliance')->has('check.rows', 4)->has('flow.rows', 8));
        $this->actingAs($user)->post('/contabilidad/cumplimiento/generar')->assertRedirect();
        $this->assertTrue(TaxDeadline::query()->exists());
        $this->actingAs($user)->get('/contabilidad/margen-productos')->assertOk();
        $this->actingAs($user)->get('/contabilidad/flujo-caja')->assertOk();
    }

    private function contact(string $id, string $name, string $type = 'juridica'): Contact
    {
        return Contact::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'is_customer' => true, 'person_type' => $type, 'identification_type' => $type === 'natural' ? '13' : '31',
            'identification' => $id, 'business_name' => $type === 'natural' ? null : $name, 'first_name' => $type === 'natural' ? $name : null, 'country_code' => 'CO', 'municipality_code' => '73001']);
    }

    private function ledger(string $date, string $account, float $debit, float $credit, ?int $contact, ?string $document = null): void
    {
        DB::table('ledger_lines')->insert(['company_id' => $this->company->id, 'date' => $date, 'account_code' => $account, 'debit' => $debit, 'credit' => $credit,
            'contact_id' => $contact, 'document' => $document ?? 'CC-1-'.uniqid(), 'document_type' => $document ? substr($document, 0, 2) : 'CC']);
    }
}
