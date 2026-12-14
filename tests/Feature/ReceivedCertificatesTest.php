<?php

namespace Tests\Feature;

use App\Mail\RetentionCertificateRequestMail;
use App\Models\Company;
use App\Models\Contact;
use App\Models\RetentionCertificate;
use App\Models\User;
use App\Services\Accounting\ReceivedWithholdings;
use App\Support\CurrentCompany;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class ReceivedCertificatesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Contact $dtg;

    private Contact $other;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::set(null);
        $this->company = Company::create(['nit' => '902001816', 'dv' => '1', 'business_name' => 'Empresa Prueba SAS', 'municipality_code' => '73001', 'department_code' => '73']);
        CurrentCompany::set($this->company->id);
        $this->dtg = $this->contact('901355758', 'Soluciones DTG SAS', 'compras@dtg.test');
        $this->other = $this->contact('800111222', 'Cliente Sin Correo SAS', null);

        // Retención en la factura: base = ingresos del mismo documento; ReteIVA sobre el IVA.
        $this->ledger('2026-03-10', '41359501', 0, 1000000, $this->other->id, 'FV-1-10');
        $this->ledger('2026-03-10', '24080501', 0, 190000, $this->other->id, 'FV-1-10');
        $this->ledger('2026-03-10', '13551501', 25000, 0, $this->other->id, 'FV-1-10');
        $this->ledger('2026-03-10', '13551701', 28500, 0, $this->other->id, 'FV-1-10');
        $this->ledger('2026-03-10', '13551801', 11040, 0, $this->other->id, 'FV-1-10');
        // Autorretención, cierre de año y otro año no cuentan.
        $this->ledger('2026-03-10', '13551901', 8000, 0, $this->other->id, 'FV-1-10');
        $this->ledger('2026-12-31', '13551501', 0, 25000, $this->other->id, 'CC-998-1');
        $this->ledger('2025-06-01', '13551501', 99000, 0, $this->other->id, 'FV-1-1');

        // Retención aplicada en el recibo de caja: la base la guarda el recibo.
        $this->ledger('2026-12-10', '13551501', 100951, 0, $this->dtg->id, 'RC-1-5');
        $this->ledger('2026-12-10', '11200501', 4704336, 0, $this->dtg->id, 'RC-1-5');
        $this->ledger('2026-12-10', '13050501', 0, 4805287, $this->dtg->id, 'RC-1-5');
        $account = DB::table('accounts')->insertGetId(['company_id' => $this->company->id, 'code' => '13551501', 'name' => 'Retefuente 2.5%', 'level' => 5, 'nature' => 'debito', 'transactional' => true]);
        $receipt = DB::table('receipts')->insertGetId(['company_id' => $this->company->id, 'type' => 'RC', 'number' => 5, 'name' => 'RC-1-5', 'date' => '2026-12-10', 'contact_id' => $this->dtg->id, 'total' => 4704336]);
        foreach ([1, 2] as $i) {
            $item = DB::table('receipt_items')->insertGetId(['receipt_id' => $receipt, 'value' => 1176084]);
            DB::table('receipt_item_adjustments')->insert(['receipt_item_id' => $item, 'kind' => 'tax', 'account_id' => $account, 'name' => 'Retefuente 2.5%', 'base' => 2019028.5, 'value' => 50475.5]);
        }
    }

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        parent::tearDown();
    }

    public function test_lists_who_withheld_from_us_with_bases_by_type(): void
    {
        $rows = collect(app(ReceivedWithholdings::class)->rows(2026))->keyBy('contact_id');

        $this->assertCount(2, $rows);
        $dtg = $rows[$this->dtg->id];
        $this->assertEquals(100951, $dtg['renta']);
        $this->assertEquals(4038057, $dtg['base_renta']);
        $this->assertEquals(100951, $dtg['total']);
        $this->assertSame('pendiente', $dtg['status']);
        $this->assertSame('901355758', $dtg['identification']);

        $o = $rows[$this->other->id];
        $this->assertEquals(25000, $o['renta'], 'El cierre de año (CC-998) y otros años no cuentan');
        $this->assertEquals(28500, $o['iva']);
        $this->assertEquals(11040, $o['ica']);
        $this->assertEquals(64540, $o['total'], 'La autorretención 135519 no la certifica un tercero');
        $this->assertEquals(1000000, $o['base_renta']);
        $this->assertEquals(190000, $o['base_iva']);
        $this->assertEquals(1000000, $o['base_ica']);
        $this->assertSame([$this->dtg->id, $this->other->id], array_column(app(ReceivedWithholdings::class)->rows(2026), 'contact_id'), 'Ordenado por total');
    }

    public function test_request_emails_the_client_with_copies_and_tracks_it(): void
    {
        Mail::fake();
        DB::table('app_settings')->insert(['company_id' => $this->company->id, 'key' => 'certificados_retencion',
            'value' => json_encode(['cc' => 'aux@jfm.test, contacto@jfm.test;gerencia@jfm.test', 'message' => 'Señores {cliente}: certificado {anio} de {empresa} NIT {nit}.'])]);
        $service = app(ReceivedWithholdings::class);
        $row = collect($service->rows(2026))->firstWhere('contact_id', $this->dtg->id);

        $service->request(2026, $row);
        $service->request(2026, $row, null, ['otra@jfm.test', 'compras@dtg.test']);

        Mail::assertSent(RetentionCertificateRequestMail::class, fn ($m) => $m->hasTo('compras@dtg.test') && $m->hasCc('aux@jfm.test') && $m->hasCc('contacto@jfm.test') && $m->hasCc('gerencia@jfm.test'));
        Mail::assertSent(RetentionCertificateRequestMail::class, fn ($m) => $m->hasCc('otra@jfm.test') && ! $m->hasCc('compras@dtg.test'));
        $mail = new RetentionCertificateRequestMail($this->company, 2026, $row, 'Señores {cliente}: certificado {anio} de {empresa} NIT {nit}.', 'envio@jfm.test', 'Empresa Prueba SAS');
        $mail->assertSeeInHtml('Señores Soluciones DTG SAS: certificado 2026 de Empresa Prueba SAS NIT 902001816-1.', false);
        $mail->assertSeeInHtml('$4.038.057');
        $mail->assertSeeInHtml('$100.951');
        $this->assertSame('Solicitud certificado de retención 2026 - Empresa Prueba SAS NIT 902001816-1', $mail->envelope()->subject);

        $rec = RetentionCertificate::query()->where('contact_id', $this->dtg->id)->first();
        $this->assertSame('solicitado', $rec->status);
        $this->assertSame(2, $rec->request_count);
        $this->assertSame('compras@dtg.test, otra@jfm.test', $rec->sent_to);

        $this->expectException(RuntimeException::class);
        $service->request(2026, collect($service->rows(2026))->firstWhere('contact_id', $this->other->id));
    }

    public function test_page_requests_all_pending_and_receives_certificates(): void
    {
        Mail::fake();
        Storage::fake('local');
        $this->seed(RolesSeeder::class);
        $user = User::factory()->create(['company_id' => $this->company->id]);
        $user->assignRole('Contador');

        $this->actingAs($user)->get('/contabilidad/certificados-por-recibir?anio=2026')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Accounting/ReceivedCertificates')->has('rows', 2)->where('year', 2026));

        $this->actingAs($user)->post('/contabilidad/certificados-por-recibir/solicitar', ['anio' => 2026, 'contact_ids' => [$this->dtg->id, $this->other->id]])
            ->assertRedirect()->assertSessionHas('success', fn ($m) => str_contains($m, '1 cliente') && str_contains($m, 'Cliente Sin Correo SAS'));
        Mail::assertSent(RetentionCertificateRequestMail::class, 1);

        $this->actingAs($user)->post("/contabilidad/certificados-por-recibir/{$this->dtg->id}/recibido",
            ['anio' => 2026, 'certified_amount' => 100000, 'file' => UploadedFile::fake()->create('cert.pdf', 20, 'application/pdf')])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'NO cuadra'));
        $row = collect(app(ReceivedWithholdings::class)->rows(2026))->firstWhere('contact_id', $this->dtg->id);
        $this->assertSame('recibido', $row['status']);
        $this->assertTrue($row['mismatch']);
        $this->assertCount(1, $row['attachments']);

        $this->actingAs($user)->post("/contabilidad/certificados-por-recibir/{$this->dtg->id}/recibido", ['anio' => 2026, 'certified_amount' => 100951])
            ->assertSessionHas('success');
        $this->assertFalse(collect(app(ReceivedWithholdings::class)->rows(2026))->firstWhere('contact_id', $this->dtg->id)['mismatch']);
    }

    private function contact(string $id, string $name, ?string $email): Contact
    {
        return Contact::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'is_customer' => true, 'person_type' => 'juridica', 'identification_type' => '31',
            'identification' => $id, 'business_name' => $name, 'email' => $email, 'country_code' => 'CO', 'municipality_code' => '73001']);
    }

    private function ledger(string $date, string $account, float $debit, float $credit, ?int $contact, string $document): void
    {
        DB::table('ledger_lines')->insert(['company_id' => $this->company->id, 'date' => $date, 'account_code' => $account, 'debit' => $debit, 'credit' => $credit,
            'contact_id' => $contact, 'document' => $document, 'document_type' => substr($document, 0, 2)]);
    }
}
