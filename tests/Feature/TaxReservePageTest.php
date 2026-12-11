<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Taxes\TaxReserve;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\DB;

class TaxReservePageTest extends TaxReserveTestCase
{
    private User $contador;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->contador = User::factory()->create(['company_id' => $this->company->id]);
        $this->contador->assignRole('Contador');
        $this->admin = User::factory()->create(['company_id' => $this->company->id]);
        $this->admin->assignRole('Administrador');
        $this->scenario();
    }

    public function test_page_shows_amount_to_separate(): void
    {
        $this->actingAs($this->contador)->get('/contabilidad/reserva-impuestos')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Accounting/TaxReserve')->where('summary.missing', 2100000)
                ->where('canSeparate', true)->where('canConfigure', false)->has('bankAccounts', 2));
    }

    public function test_settings_save_reserve_accounts_and_emails(): void
    {
        $this->actingAs($this->contador)->post('/contabilidad/reserva-impuestos/ajustes', ['enabled' => true, 'accounts' => [$this->reserve], 'emails' => 'a@x.test'])->assertForbidden();

        $this->actingAs($this->admin)->post('/contabilidad/reserva-impuestos/ajustes', ['enabled' => true, 'accounts' => [$this->operating], 'emails' => 'a@x.test, b@x.test'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $s = app(TaxReserve::class)->settings();
        $this->assertSame([$this->operating], $s['accounts']);
        $this->assertSame(['a@x.test', 'b@x.test'], $s['emails']);

        $foreign = DB::table('bank_accounts')->insertGetId(['company_id' => $this->otherCompanyId(), 'account_id' => DB::table('accounts')->insertGetId(['company_id' => $this->otherCompanyId(),
            'code' => '11200599', 'name' => 'Ajena', 'level' => 5, 'nature' => 'debito', 'transactional' => true]), 'name' => 'Ajena', 'kind' => 'banco', 'active' => true]);
        $this->actingAs($this->admin)->post('/contabilidad/reserva-impuestos/ajustes', ['enabled' => true, 'accounts' => [$foreign], 'emails' => ''])->assertSessionHasErrors('accounts.0');
    }

    public function test_separate_registers_transfer_and_lowers_missing(): void
    {
        $this->actingAs($this->contador)->post('/contabilidad/reserva-impuestos/separar', ['from_id' => $this->operating, 'to_id' => $this->reserve, 'value' => 2100000, 'date' => '2026-12-10'])
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(1, JournalEntry::query()->where('source_type', 'money_transfer')->count());
        $this->assertEquals(0, app(TaxReserve::class)->summary()['missing']);
    }

    public function test_separate_requires_target_to_be_a_reserve_account(): void
    {
        $this->actingAs($this->contador)->post('/contabilidad/reserva-impuestos/separar', ['from_id' => $this->reserve, 'to_id' => $this->operating, 'value' => 1000, 'date' => '2026-12-10'])
            ->assertSessionHasErrors('to_id');
        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_separate_rejects_reserve_to_reserve_and_future_dates(): void
    {
        $second = $this->bank('11200503', 'Segunda reserva');
        $this->setting('reserva_impuestos', ['enabled' => true, 'accounts' => [$this->reserve, $second], 'emails' => '']);
        $this->actingAs($this->contador)->post('/contabilidad/reserva-impuestos/separar', ['from_id' => $second, 'to_id' => $this->reserve, 'value' => 1000, 'date' => '2026-12-10'])
            ->assertSessionHasErrors('from_id');
        $this->actingAs($this->contador)->post('/contabilidad/reserva-impuestos/separar', ['from_id' => $this->operating, 'to_id' => $this->reserve, 'value' => 1000, 'date' => '2026-12-20'])
            ->assertSessionHasErrors('date');
        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_settings_change_vat_period_and_rebuild_deadlines(): void
    {
        app(\App\Services\Taxes\TaxCalendar::class)->generate();
        $this->assertTrue(\App\Models\TaxDeadline::query()->where('label', 'IVA noviembre–diciembre 2026')->exists());

        $this->actingAs($this->admin)->post('/contabilidad/reserva-impuestos/ajustes', ['enabled' => false, 'accounts' => [$this->reserve], 'emails' => '', 'iva_period' => 'Cuatrimestral'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Cuatrimestral', \App\Services\Sales\CollectionAutomation::settings('cumplimiento')['iva_period']);
        $this->assertSame('gerencia@jfm.test', \App\Services\Sales\CollectionAutomation::settings('cumplimiento')['emails'], 'no borra los demás ajustes de cumplimiento');
        $this->assertFalse(\App\Models\TaxDeadline::query()->where('label', 'IVA noviembre–diciembre 2026')->exists());
        $s = app(TaxReserve::class)->summary();
        $this->assertSame(['from' => '2026-09-01', 'to' => '2026-12-31'], $s['vat_period']);
        $this->assertSame('2027-01', substr(collect($s['obligations'])->keyBy('key')['iva']['due_date'], 0, 7));
        $this->actingAs($this->admin)->get('/contabilidad/reserva-impuestos')->assertInertia(fn ($p) => $p->where('settings.iva_period', 'Cuatrimestral'));

        $this->actingAs($this->admin)->post('/contabilidad/reserva-impuestos/ajustes', ['accounts' => [], 'iva_period' => 'Mensual'])->assertSessionHasErrors('iva_period');
    }

    private function otherCompanyId(): int
    {
        return (int) DB::table('companies')->where('nit', '800111222')->value('id');
    }
}
