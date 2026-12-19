<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Contact;
use App\Models\DianSetting;
use App\Models\DianTransmission;
use App\Models\SalesDocument;
use App\Services\Dian\DianService;
use App\Support\CurrentCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * JFM: una nota crédito cuya factura no tiene CUFE (por ejemplo, una factura emitida en Siigo cargada sin él)
 * la rechaza la DIAN con CBG02/CBG04. No se envía y el mensaje dice qué falta.
 */
class NotaSinCufeTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Contact $contact;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['nit' => '902001816', 'business_name' => 'Pruebas NC', 'municipality_code' => '73001', 'department_code' => '73']);
        CurrentCompany::set($this->company->id);
        $this->contact = Contact::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'identification' => '900000001', 'name' => 'Cliente', 'is_customer' => true]);
    }

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        parent::tearDown();
    }

    private function doc(array $attrs): SalesDocument
    {
        return SalesDocument::withoutGlobalScopes()->forceCreate($attrs + ['company_id' => $this->company->id, 'contact_id' => $this->contact->id,
            'date' => '2026-12-14', 'source' => 'erp', 'status' => 'issued', 'total' => 1000]);
    }

    private function dian(): DianService
    {
        return new DianService(DianSetting::current()->forceFill(['environment' => 'produccion', 'simulated' => true]), $this->company);
    }

    public function test_nota_de_factura_sin_cufe_no_se_envia(): void
    {
        $fv = $this->doc(['type' => 'FV', 'number' => 37, 'name' => 'FEJF37', 'cufe' => null]);
        $nc = $this->doc(['type' => 'NC', 'number' => 29, 'name' => 'NC-1-29', 'related_document_id' => $fv->id, 'reason' => '2']);

        try {
            $this->dian()->emit($nc);
            $this->fail('Debió negarse a enviar la nota.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('FEJF37', $e->getMessage());
            $this->assertStringContainsString('no tiene CUFE', $e->getMessage());
        }
        $this->assertSame(0, DianTransmission::withoutGlobalScopes()->count());
    }

    public function test_nota_sin_factura_no_se_envia(): void
    {
        $nc = $this->doc(['type' => 'NC', 'number' => 30, 'name' => 'NC-1-30', 'reason' => '2']);

        $this->assertStringContainsString('no indica la factura', (string) $this->dian()->referenceProblem($nc));
    }

    public function test_factura_externa_sin_cufe_no_se_envia(): void
    {
        $nc = $this->doc(['type' => 'NC', 'number' => 31, 'name' => 'NC-1-31', 'reason' => '2', 'external_invoice' => ['numero' => 'FE9', 'cufe' => '', 'fecha' => '2026-11-01']]);

        $this->assertStringContainsString('FE9', (string) $this->dian()->referenceProblem($nc));
    }

    public function test_nota_con_cufe_y_factura_pasan_el_control(): void
    {
        $fv = $this->doc(['type' => 'FV', 'number' => 43, 'name' => 'FEJF43', 'cufe' => str_repeat('a', 96)]);
        $nc = $this->doc(['type' => 'NC', 'number' => 32, 'name' => 'NC-1-32', 'related_document_id' => $fv->id, 'reason' => '2']);
        $ext = $this->doc(['type' => 'NC', 'number' => 33, 'name' => 'NC-1-33', 'reason' => '2', 'external_invoice' => ['numero' => 'FE9', 'cufe' => 'abc', 'fecha' => '2026-11-01']]);

        $this->assertNull($this->dian()->referenceProblem($nc));
        $this->assertNull($this->dian()->referenceProblem($ext));
        $this->assertNull($this->dian()->referenceProblem($fv));
    }
}
