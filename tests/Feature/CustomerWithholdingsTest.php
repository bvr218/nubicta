<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Contact;
use App\Models\Tax;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Retenciones que un cliente le practica a la empresa: se guardan en su ficha y la búsqueda de terceros las entrega a la factura. */
class CustomerWithholdingsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private array $tax = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        \Illuminate\Support\Facades\DB::table('departments')->insertOrIgnore(['code' => '73', 'name' => 'Tolima']);
        \Illuminate\Support\Facades\DB::table('municipalities')->insertOrIgnore(['code' => '73001', 'department_code' => '73', 'name' => 'Ibagué']);
        $company = Company::create(['nit' => '900000001', 'business_name' => 'Empresa Prueba SAS', 'municipality_code' => '73001', 'department_code' => '73']);
        $this->user = User::factory()->create(['company_id' => $company->id, 'active' => true]);
        $this->user->assignRole('Administrador');
        foreach ([['Retefuente', 'Retefuente compras 2,5 %', 2.5, 1000000], ['ReteIVA', 'ReteIVA 15 %', 15, 1000000], ['ReteICA', 'ReteICA 6 x mil', 6, 0]] as [$type, $name, $pct, $min]) {
            $this->tax[$type] = Tax::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => $name, 'type' => $type, 'percentage' => $pct, 'base_minimum' => $min, 'active' => true]);
        }
    }

    private function payload(array $extra = []): array
    {
        return [
            'is_customer' => true, 'person_type' => 'juridica', 'identification_type' => '31', 'identification' => '800000002',
            'business_name' => 'Cliente Retenedor SAS', 'vat_responsible' => true, 'fiscal_responsibilities' => ['O-13'],
            'country_code' => 'CO', 'municipality_code' => '73001', 'department_code' => '73', ...$extra,
        ];
    }

    public function test_contact_saves_the_withholdings_the_customer_applies_and_lookup_returns_them(): void
    {
        $this->actingAs($this->user)->post('/terceros', $this->payload(['customer_withholdings' => [
            'Retefuente' => $this->tax['Retefuente']->id, 'ReteIVA' => $this->tax['ReteIVA']->id, 'ReteICA' => null,
        ]]))->assertRedirect()->assertSessionHasNoErrors();

        $contact = Contact::withoutGlobalScopes()->where('identification', '800000002')->firstOrFail();
        $this->assertEquals(['Retefuente' => $this->tax['Retefuente']->id, 'ReteIVA' => $this->tax['ReteIVA']->id], $contact->customer_withholdings);

        $found = $this->actingAs($this->user)->getJson("/api/buscar/terceros?id={$contact->id}")->assertOk()->json('0');
        $this->assertEquals(['Retefuente' => $this->tax['Retefuente']->id, 'ReteIVA' => $this->tax['ReteIVA']->id], $found['customer_withholdings']);
    }

    public function test_a_tax_of_another_type_is_rejected(): void
    {
        $this->actingAs($this->user)->post('/terceros', $this->payload(['customer_withholdings' => ['ReteIVA' => $this->tax['Retefuente']->id]]))
            ->assertSessionHasErrors('customer_withholdings.ReteIVA');
    }

    public function test_contact_without_withholdings_keeps_null(): void
    {
        $this->actingAs($this->user)->post('/terceros', $this->payload(['customer_withholdings' => ['Retefuente' => null, 'ReteIVA' => null, 'ReteICA' => null]]))
            ->assertSessionHasNoErrors();

        $this->assertNull(Contact::withoutGlobalScopes()->where('identification', '800000002')->value('customer_withholdings'));
        $found = $this->actingAs($this->user)->getJson('/api/buscar/terceros?q=800000002')->assertOk()->json('0');
        $this->assertSame([], $found['customer_withholdings']);
    }
}
