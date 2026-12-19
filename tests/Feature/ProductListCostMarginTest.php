<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Tax;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** La lista de productos muestra costo promedio, precio de venta y rentabilidad proyectada. */
class ProductListCostMarginTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private function user(bool $costs): User
    {
        $this->seed(RolesSeeder::class);
        $this->company = Company::create(['nit' => '900', 'business_name' => 'E', 'municipality_code' => '73001', 'department_code' => '73', 'tax_regime' => '48']);
        $u = User::factory()->create(['company_id' => $this->company->id, 'active' => true]);
        if ($costs) {
            $u->assignRole('Administrador');
        } else {
            $u->assignRole(Role::findOrCreate('SoloInventario')->givePermissionTo('inventario.ver'));
        }

        return $u;
    }

    private function product(array $attrs, ?float $price, ?float $iva = null): Product
    {
        $p = Product::create(['company_id' => $this->company->id, 'type' => 'Product', 'unit_code' => '94', 'unit_label' => 'unidad', 'active' => true, 'stock_control' => true, ...$attrs]);
        if ($price !== null) {
            $list = PriceList::firstOrCreate(['company_id' => $this->company->id, 'name' => 'General'], ['position' => 1, 'active' => true]);
            $p->prices()->create(['price_list_id' => $list->id, 'value' => $price]);
        }
        if ($iva !== null) {
            $tax = Tax::create(['company_id' => $this->company->id, 'name' => "IVA $iva%", 'type' => 'IVA', 'percentage' => $iva, 'active' => true]);
            $p->taxes()->attach($tax->id);
        }

        return $p;
    }

    public function test_lista_trae_costo_utilidad_y_margen_sobre_el_precio_sin_iva(): void
    {
        $u = $this->user(true);
        $this->product(['code' => 'A', 'name' => 'Sin IVA incluido', 'average_cost' => 60000], 100000, 19);
        $this->product(['code' => 'B', 'name' => 'Con IVA incluido', 'average_cost' => 60000, 'tax_included' => true], 119000, 19);
        $this->product(['code' => 'C', 'name' => 'Sin precio', 'average_cost' => 60000], null);
        $this->product(['code' => 'D', 'name' => 'Sin costo', 'average_cost' => 0], 100000);

        $this->actingAs($u)->get('/productos?orden=codigo')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('canSeeCosts', true)
            ->where('products.data.0.cost', 60000)->where('products.data.0.profit', 40000)->where('products.data.0.margin', 40)
            ->where('products.data.1.cost', 60000)->where('products.data.1.profit', 40000)->where('products.data.1.margin', 40)
            ->where('products.data.2.cost', 60000)->where('products.data.2.profit', null)->where('products.data.2.margin', null)
            ->where('products.data.3.cost', null)->where('products.data.3.profit', null)->where('products.data.3.margin', null)
            ->etc());
    }

    public function test_sin_permiso_de_costos_no_viajan_costo_ni_margen(): void
    {
        $u = $this->user(false);
        $this->product(['code' => 'A', 'name' => 'P', 'average_cost' => 60000], 100000);

        $this->actingAs($u)->get('/productos')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('canSeeCosts', false)
            ->missing('products.data.0.cost')->missing('products.data.0.profit')->missing('products.data.0.margin')
            ->where('products.data.0.prices.0', 100000)
            ->etc());
    }
}
