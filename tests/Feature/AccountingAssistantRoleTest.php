<?php

namespace Tests\Feature;

use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AccountingAssistantRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_accounting_assistant_records_but_cannot_annul_close_or_configure(): void
    {
        $this->seed(RolesSeeder::class);
        $role = Role::findByName('Auxiliar contable', 'web');

        foreach (['compras.crear', 'compras.editar', 'bancos.crear', 'contabilidad.crear', 'contabilidad.editar', 'reportes.ver', 'inventario.ver_costos'] as $p) {
            $this->assertTrue($role->hasPermissionTo($p), "debería tener $p");
        }
        foreach (['contabilidad.anular', 'contabilidad.cerrar_periodo', 'configuracion.parametros', 'nomina.enviar_dian', 'ventas.crear', 'usuarios.crear'] as $p) {
            $this->assertFalse($role->permissions->contains('name', $p), "no debería tener $p");
        }

        $contador = Role::findByName('Contador', 'web')->permissions->pluck('name');
        $this->assertEmpty($role->permissions->pluck('name')->diff($contador), 'el auxiliar contable es un subconjunto del contador');
    }
}
