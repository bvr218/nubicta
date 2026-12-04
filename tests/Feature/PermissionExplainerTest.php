<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Support\PermissionExplainer;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** El explicador central arma el mensaje humano de un permiso negado. */
class PermissionExplainerTest extends TestCase
{
    use RefreshDatabase;

    private Company $companyA;

    private Company $companyB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->companyA = Company::create(['nit' => '5910463', 'business_name' => 'Empresa A', 'municipality_code' => '73001', 'department_code' => '73']);
        $this->companyB = Company::create(['nit' => '9001112', 'business_name' => 'Empresa B', 'municipality_code' => '73001', 'department_code' => '73']);
    }

    private function user(int $companyId, string $role, string $name = 'Usuario'): User
    {
        $user = User::factory()->create(['company_id' => $companyId, 'name' => $name, 'active' => true]);
        $user->assignRole($role);

        return $user;
    }

    public function test_explica_permiso_conocido(): void
    {
        $aux = $this->user($this->companyA->id, 'Auxiliar contable', 'Ana Auxiliar');
        $this->user($this->companyA->id, 'Administrador', 'Laura Gómez');
        $this->user($this->companyB->id, 'Administrador', 'Otro Admin');

        $result = PermissionExplainer::explain($aux, 'ventas.crear');

        $this->assertSame(
            'No puedes crear en Ventas: tu perfil «Auxiliar contable» no tiene ese permiso. Pídeselo a Laura Gómez (administrador).',
            $result['message']
        );
        $this->assertTrue($result['requestable']);
        $this->assertSame('ventas.crear', $result['permission']);
        $this->assertSame('Auxiliar contable', $result['role']);
        $adminNames = array_column($result['admins'], 'name');
        $this->assertContains('Laura Gómez', $adminNames);
        $this->assertNotContains('Otro Admin', $adminNames);
    }

    public function test_permiso_desconocido_da_mensaje_generico(): void
    {
        $aux = $this->user($this->companyA->id, 'Auxiliar contable');

        $result = PermissionExplainer::explain($aux, null);

        $this->assertSame('No tienes permiso para hacer esto. Pídeselo al administrador de la empresa.', $result['message']);
        $this->assertFalse($result['requestable']);
    }

    public function test_varios_admins_se_unen_con_o(): void
    {
        $aux = $this->user($this->companyA->id, 'Auxiliar contable');
        $this->user($this->companyA->id, 'Administrador', 'Ana');
        $this->user($this->companyA->id, 'Administrador', 'Beto');

        $result = PermissionExplainer::explain($aux, 'ventas.crear');

        $this->assertStringContainsString('Pídeselo a Ana o Beto (administrador).', $result['message']);
    }

    public function test_is_known_distingue_permisos_del_catalogo(): void
    {
        $this->assertTrue(PermissionExplainer::isKnown('ventas.crear'));
        $this->assertFalse(PermissionExplainer::isKnown('hackear.todo'));
        $this->assertFalse(PermissionExplainer::isKnown('ventas'));
    }
}
