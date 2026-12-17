<?php

namespace Tests\Feature\Multiempresa;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Role;
use App\Models\User;
use App\Support\CurrentCompany;
use App\Support\Multiempresa\Teams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Configuración > Perfiles administra solo las copias de roles de la empresa activa. */
class PerfilesEmpresaTest extends TestCase
{
    use RefreshDatabase;

    private Company $uno;

    private Company $dos;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::set(null);
        DB::table('departments')->insertOrIgnore(['code' => '73', 'name' => 'Tolima']);
        DB::table('municipalities')->insertOrIgnore(['code' => '73001', 'department_code' => '73', 'name' => 'Ibagué']);
        $this->uno = Company::create(['nit' => '900000001', 'business_name' => 'Empresa Uno', 'municipality_code' => '73001', 'department_code' => '73']);
        $this->dos = Company::create(['nit' => '900000002', 'business_name' => 'Empresa Dos', 'municipality_code' => '73001', 'department_code' => '73']);
        Role::query()->delete(); // por si alguna migración sembró perfiles plantilla
        foreach (['ventas.ver', 'ventas.crear', 'compras.ver', 'configuracion.usuarios'] as $p) {
            Permission::create(['name' => $p, 'guard_name' => 'web']);
        }
        Role::create(['name' => 'Administrador', 'guard_name' => 'web', 'team_id' => null]);
        Role::create(['name' => 'Vendedor', 'guard_name' => 'web', 'team_id' => null])->syncPermissions(['ventas.ver']);
        foreach ([$this->uno->id, $this->dos->id] as $id) {
            Teams::copyTemplateRoles($id);
        }
    }

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        parent::tearDown();
    }

    private function usuario(array $membresias): User
    {
        $user = User::factory()->create(['company_id' => array_key_first($membresias), 'active' => true]);
        CompanyUser::where('user_id', $user->id)->delete();
        foreach ($membresias as $id => $activa) {
            CompanyUser::create(['company_id' => $id, 'user_id' => $user->id, 'active' => $activa]);
        }

        return $user;
    }

    private function rol(?int $companyId, string $name): Role
    {
        return Role::query()->where('team_id', $companyId)->where('name', $name)->firstOrFail();
    }

    private function rolEn(User $user, int $companyId, string $rol): void
    {
        Teams::using($companyId, fn () => $user->assignRole($this->rol($companyId, $rol)));
    }

    private function adminDeUno(): User
    {
        $admin = $this->usuario([$this->uno->id => true]);
        $this->rolEn($admin, $this->uno->id, 'Administrador');

        return $admin;
    }

    private function enUno(User $user): static
    {
        return $this->actingAs($user)->withSession([CurrentCompany::SESSION_KEY => $this->uno->id]);
    }

    private function permisos(Role $role): array
    {
        return $role->fresh()->permissions->pluck('name')->sort()->values()->all();
    }

    public function test_editar_perfil_en_una_empresa_no_cambia_otra(): void
    {
        $vendedorUno = $this->rol($this->uno->id, 'Vendedor');

        $this->enUno($this->adminDeUno())->put("/configuracion/perfiles/{$vendedorUno->id}", [
            'name' => 'Vendedor', 'permissions' => ['ventas.ver', 'ventas.crear'],
        ])->assertRedirect('/configuracion/perfiles')->assertSessionHas('success');

        $this->assertSame(['ventas.crear', 'ventas.ver'], $this->permisos($vendedorUno));
        $this->assertSame(['ventas.ver'], $this->permisos($this->rol($this->dos->id, 'Vendedor')));
        $this->assertSame(['ventas.ver'], $this->permisos($this->rol(null, 'Vendedor')));
    }

    public function test_conteo_de_usuarios_es_de_la_empresa(): void
    {
        $admin = $this->adminDeUno();
        $activo = $this->usuario([$this->uno->id => true, $this->dos->id => true]);
        $this->rolEn($activo, $this->uno->id, 'Vendedor');
        $this->rolEn($activo, $this->dos->id, 'Vendedor');
        $inactivo = $this->usuario([$this->uno->id => false]);
        $this->rolEn($inactivo, $this->uno->id, 'Vendedor');
        foreach (range(1, 2) as $_) {
            $this->rolEn($this->usuario([$this->dos->id => true]), $this->dos->id, 'Vendedor');
        }

        $this->enUno($admin)->get('/configuracion/perfiles')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Roles/Index')
            ->where('roles', fn ($roles) => collect($roles)->pluck('users_count', 'name')->all() === ['Administrador' => 1, 'Vendedor' => 1]
                && collect($roles)->every(fn ($r) => (int) $this->rol($this->uno->id, $r['name'])->id === (int) $r['id'])));
    }

    public function test_perfil_de_otra_empresa_da_404(): void
    {
        $admin = $this->adminDeUno();
        $vendedorDos = $this->rol($this->dos->id, 'Vendedor');
        $plantilla = $this->rol(null, 'Vendedor');

        foreach ([$vendedorDos, $plantilla] as $role) {
            $this->enUno($admin)->get("/configuracion/perfiles/{$role->id}/editar")->assertNotFound();
            $this->enUno($admin)->put("/configuracion/perfiles/{$role->id}", [
                'name' => 'Vendedor', 'permissions' => ['ventas.ver', 'compras.ver'],
            ])->assertNotFound();
            $this->assertSame(['ventas.ver'], $this->permisos($role));
        }
    }

    public function test_crear_perfil_queda_en_la_empresa_activa(): void
    {
        $this->enUno($this->adminDeUno())->post('/configuracion/perfiles', ['name' => 'Bodega', 'permissions' => ['compras.ver']])
            ->assertRedirect('/configuracion/perfiles');

        $bodega = $this->rol($this->uno->id, 'Bodega');
        $this->assertSame(['compras.ver'], $this->permisos($bodega));
        $this->assertSame(1, Role::query()->where('name', 'Bodega')->count());
    }

    public function test_crear_perfil_con_nombre_de_otra_empresa_se_permite(): void
    {
        Role::create(['name' => 'Bodega', 'guard_name' => 'web', 'team_id' => $this->dos->id]);

        $this->enUno($this->adminDeUno())->post('/configuracion/perfiles', ['name' => 'Bodega', 'permissions' => []])
            ->assertSessionHasNoErrors();

        $this->assertNotNull(Role::query()->where('team_id', $this->uno->id)->where('name', 'Bodega')->first());
    }

    public function test_listado_no_copia_nada_y_muestra_plantillas_sin_copia_y_no_otras_empresas(): void
    {
        $contador = Role::create(['name' => 'Contador', 'guard_name' => 'web', 'team_id' => null]);
        $contador->syncPermissions(['compras.ver']);
        Role::create(['name' => 'Solo dos', 'guard_name' => 'web', 'team_id' => $this->dos->id]);
        $antes = Role::query()->count();

        $this->enUno($this->adminDeUno())->get('/configuracion/perfiles')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('roles', fn ($roles) => collect($roles)->map(fn ($r) => [$r['name'], $r['template'], $r['id']])->all() === [
                ['Administrador', false, $this->rol($this->uno->id, 'Administrador')->id],
                ['Contador', true, $contador->id],
                ['Vendedor', false, $this->rol($this->uno->id, 'Vendedor')->id],
            ]));

        $this->assertSame($antes, Role::query()->count());
    }

    public function test_personalizar_plantilla_crea_la_copia_y_abre_su_edicion(): void
    {
        $contador = Role::create(['name' => 'Contador', 'guard_name' => 'web', 'team_id' => null]);
        $contador->syncPermissions(['compras.ver']);
        $admin = $this->adminDeUno();

        $response = $this->enUno($admin)->post("/configuracion/perfiles/plantillas/{$contador->id}/personalizar");

        $copia = $this->rol($this->uno->id, 'Contador');
        $response->assertRedirect("/configuracion/perfiles/{$copia->id}/editar");
        $this->assertSame($contador->id, (int) $copia->template_id);
        $this->assertSame(['compras.ver'], $this->permisos($copia));
        $this->enUno($admin)->post("/configuracion/perfiles/plantillas/{$contador->id}/personalizar")
            ->assertRedirect("/configuracion/perfiles/{$copia->id}/editar");
        $this->enUno($admin)->post("/configuracion/perfiles/plantillas/{$this->rol($this->dos->id, 'Vendedor')->id}/personalizar")->assertNotFound();
    }

    public function test_asignar_plantilla_sin_copia_en_usuarios_asigna_la_copia_de_la_empresa(): void
    {
        $contador = Role::create(['name' => 'Contador', 'guard_name' => 'web', 'team_id' => null]);
        $contador->syncPermissions(['compras.ver']);
        $admin = $this->adminDeUno();

        $this->enUno($admin)->get('/configuracion/usuarios/crear')
            ->assertInertia(fn (Assert $page) => $page->where('roles', fn ($r) => collect($r)->contains('Contador')));
        $this->enUno($admin)->post('/configuracion/usuarios', [
            'name' => 'Contadora', 'email' => 'contadora@test.co', 'password' => 'Clave12345', 'roles' => ['Contador'],
        ])->assertSessionHasNoErrors();

        $user = User::where('email', 'contadora@test.co')->firstOrFail();
        $copia = $this->rol($this->uno->id, 'Contador');
        $this->assertSame([$copia->id], DB::table('model_has_roles')->where('model_id', $user->id)->pluck('role_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame($contador->id, (int) $copia->template_id);

        $this->enUno($admin)->put("/configuracion/perfiles/{$copia->id}", ['name' => 'Contador', 'permissions' => ['ventas.crear']])
            ->assertSessionHasNoErrors();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertTrue(Teams::using($this->uno->id, fn () => $user->fresh()->hasPermissionTo('ventas.crear')));
        $this->assertFalse(Teams::using($this->uno->id, fn () => $user->fresh()->hasPermissionTo('compras.ver')));
        $this->assertSame(['compras.ver'], $this->permisos($contador));
    }

    public function test_renombrar_copia_de_plantilla_no_la_revive(): void
    {
        $admin = $this->adminDeUno();
        $copia = $this->rol($this->uno->id, 'Vendedor');

        $this->enUno($admin)->put("/configuracion/perfiles/{$copia->id}", ['name' => 'Comercial', 'permissions' => ['ventas.ver', 'ventas.crear']])
            ->assertSessionHasNoErrors();

        $this->enUno($admin)->get('/configuracion/perfiles')->assertInertia(fn (Assert $page) => $page
            ->where('roles', fn ($roles) => collect($roles)->pluck('name')->all() === ['Administrador', 'Comercial']));
        Teams::copyTemplateRoles($this->uno->id);
        $this->enUno($admin)->get('/configuracion/usuarios/crear')
            ->assertInertia(fn (Assert $page) => $page->where('roles', fn ($r) => collect($r)->values()->all() === ['Administrador', 'Comercial']));
        $this->enUno($admin)->post('/configuracion/usuarios', [
            'name' => 'Uno', 'email' => 'uno@test.co', 'password' => 'Clave12345', 'roles' => ['Vendedor'],
        ])->assertSessionHasErrors('roles.0');

        // Por nombre en código (semillas, comandos) «Vendedor» es la copia renombrada de la empresa.
        $persona = $this->usuario([$this->uno->id => true]);
        Teams::using($this->uno->id, fn () => $persona->assignRole('Vendedor'));
        $this->assertSame([$copia->id], DB::table('model_has_roles')->where('model_id', $persona->id)->pluck('role_id')->map(fn ($id) => (int) $id)->all());

        $this->assertNull(Role::query()->where('team_id', $this->uno->id)->where('name', 'Vendedor')->first());
    }

    public function test_copiar_plantillas_es_idempotente_y_no_pisa_copias_editadas(): void
    {
        Role::create(['name' => 'Contador', 'guard_name' => 'web', 'team_id' => null])->syncPermissions(['compras.ver']);
        $tres = Company::create(['nit' => '900000003', 'business_name' => 'Empresa Tres', 'municipality_code' => '73001', 'department_code' => '73']);
        $this->rol($this->uno->id, 'Vendedor')->syncPermissions(['ventas.crear']);

        Teams::copyTemplateRoles($tres->id);
        Teams::copyTemplateRoles($tres->id);
        Teams::copyTemplateRoles($this->uno->id);

        $this->assertSame(['Administrador', 'Contador', 'Vendedor'], Role::query()->where('team_id', $tres->id)->orderBy('name')->pluck('name')->all());
        $this->assertSame(['ventas.ver'], $this->permisos($this->rol($tres->id, 'Vendedor')));
        $this->assertSame(['compras.ver'], $this->permisos($this->rol($tres->id, 'Contador')));
        $this->assertSame(['ventas.crear'], $this->permisos($this->rol($this->uno->id, 'Vendedor')));
    }
}
