<?php

namespace Tests\Feature\Multiempresa;

use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Role;
use App\Models\Tax;
use App\Models\User;
use App\Services\Companies\CompanyBootstrapper;
use App\Support\CurrentCompany;
use App\Support\Multiempresa\Teams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** «Crear empresa» del selector: una empresa nueva lista para trabajar, con el creador como Administrador. */
class CrearEmpresaTest extends TestCase
{
    use RefreshDatabase;

    private Company $uno;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::set(null);
        DB::table('departments')->insertOrIgnore(['code' => '73', 'name' => 'Tolima']);
        DB::table('municipalities')->insertOrIgnore(['code' => '73001', 'department_code' => '73', 'name' => 'Ibagué']);
        $this->uno = Company::create(['nit' => '900000001', 'business_name' => 'Empresa Uno', 'municipality_code' => '73001', 'department_code' => '73']);
        Role::query()->delete(); // por si alguna migración sembró perfiles plantilla
        foreach (['configuracion.empresa', 'ventas.ver'] as $p) {
            Permission::findOrCreate($p, 'web');
        }
        Role::create(['name' => 'Administrador', 'guard_name' => 'web', 'team_id' => null]);
        Role::create(['name' => 'Vendedor', 'guard_name' => 'web', 'team_id' => null])->syncPermissions(['ventas.ver']);
        Teams::copyTemplateRoles($this->uno->id);
    }

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        parent::tearDown();
    }

    private function usuarioCon(string $rol): User
    {
        $user = User::factory()->create(['company_id' => $this->uno->id, 'active' => true]);
        CompanyUser::updateOrCreate(['company_id' => $this->uno->id, 'user_id' => $user->id], ['active' => true]);
        Teams::forUserIn($user, $this->uno->id, fn (User $u) => $u->assignRole($rol));

        return $user;
    }

    private function datos(array $extra = []): array
    {
        return [
            'person_type' => 'juridica', 'nit' => '900123456', 'name' => 'Empresa Nueva SAS',
            'municipality_code' => '73001', 'vat_responsible' => true, 'email' => 'nueva@example.com', ...$extra,
        ];
    }

    public function test_crea_empresa_con_valores_por_defecto_y_creador_admin(): void
    {
        $admin = $this->usuarioCon('Administrador');
        $admin->forceFill(['is_superadmin' => true])->save();

        $this->actingAs($admin)->withSession(['active_company_id' => $this->uno->id])
            ->get('/empresas/crear')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Settings/NewCompany')->where('auth.create_company_url', '/empresas/crear'));

        $response = $this->actingAs($admin)->withSession(['active_company_id' => $this->uno->id])
            ->post('/empresas', $this->datos());

        $nueva = Company::where('nit', '900123456')->firstOrFail();
        $response->assertRedirect('/configuracion/empresa')
            ->assertSessionHas('success', 'Empresa creada. Completa sus datos.')
            ->assertSessionHas(CurrentCompany::SESSION_KEY, $nueva->id);

        $this->assertSame('Empresa Nueva SAS', $nueva->business_name);
        $this->assertSame('73', $nueva->department_code);
        $this->assertSame('48', $nueva->tax_regime);
        $this->assertSame('nueva@example.com', $nueva->email);
        $this->assertGreaterThan(0, Account::withoutGlobalScopes()->where('company_id', $nueva->id)->count());
        $this->assertGreaterThan(0, Tax::withoutGlobalScopes()->where('company_id', $nueva->id)->count());
        $this->assertTrue(DB::table('warehouses')->where('company_id', $nueva->id)->where('is_default', true)->exists());
        $this->assertSame(4, DB::table('payment_methods')->where('company_id', $nueva->id)->count());
        $dian = DB::table('dian_settings')->where('company_id', $nueva->id)->first();
        $this->assertNotNull($dian);
        $this->assertTrue((bool) $dian->simulated);
        $this->assertSame('habilitacion', $dian->environment);

        $this->assertTrue($admin->fresh()->belongsToCompany($nueva->id));
        $this->assertSame($nueva->id, (int) $admin->fresh()->company_id);
        $this->assertTrue(Teams::forUserIn($admin->fresh(), $nueva->id, fn (User $u) => $u->hasRole('Administrador')));
        $this->assertTrue(Role::query()->where('team_id', $nueva->id)->where('name', 'Vendedor')->exists());
        // Sigue siendo Administrador en la empresa de la que partió.
        $this->assertTrue(Teams::forUserIn($admin->fresh(), $this->uno->id, fn (User $u) => $u->hasRole('Administrador')));
    }

    public function test_administrador_de_todas_las_empresas_queda_administrador_de_la_nueva(): void
    {
        $dos = Company::create(['nit' => '900000002', 'business_name' => 'Empresa Dos', 'municipality_code' => '73001', 'department_code' => '73']);
        Teams::copyTemplateRoles($dos->id);
        $global = $this->usuarioCon('Administrador');
        CompanyUser::updateOrCreate(['company_id' => $dos->id, 'user_id' => $global->id], ['active' => true]);
        Teams::forUserIn($global, $dos->id, fn (User $u) => $u->assignRole('Administrador'));
        $this->assertTrue(Teams::isAdminEverywhere($global));
        $creador = $this->usuarioCon('Administrador'); // Superadmin y Administrador solo en la empresa Uno
        $creador->forceFill(['is_superadmin' => true])->save();
        $this->assertTrue(Teams::isAdminEverywhere($creador));
        $vendedor = $this->usuarioCon('Vendedor');

        $this->actingAs($creador)->withSession(['active_company_id' => $this->uno->id])
            ->post('/empresas', $this->datos())->assertRedirect('/configuracion/empresa');
        $nueva = Company::where('nit', '900123456')->firstOrFail();

        $this->assertTrue($global->fresh()->belongsToCompany($nueva->id));
        $this->assertTrue(Teams::isAdminEverywhere($global->fresh()));
        $copia = Role::query()->where('team_id', $nueva->id)->where('name', 'Administrador')->firstOrFail();
        foreach ([$global, $creador] as $user) {
            $roles = DB::table('model_has_roles')->where('model_id', $user->id)->where('team_id', $nueva->id)->pluck('role_id')->all();
            $this->assertSame([$copia->id], array_map('intval', $roles));
        }
        // No se agrega a quien no era Administrador en todas.
        $this->assertFalse($vendedor->fresh()->belongsToCompany($nueva->id));
    }

    public function test_dv_se_calcula(): void
    {
        $admin = $this->usuarioCon('Administrador');

        $company = app(CompanyBootstrapper::class)->create($this->datos(['person_type' => 'natural', 'vat_responsible' => false]), $admin);

        $this->assertSame('8', $company->dv);
        $this->assertSame('13', $company->identification_type);
        $this->assertSame('49', $company->tax_regime);
    }

    public function test_nit_repetido_se_rechaza(): void
    {
        $admin = $this->usuarioCon('Administrador');
        $admin->forceFill(['is_superadmin' => true])->save();

        $this->actingAs($admin)->withSession(['active_company_id' => $this->uno->id])
            ->post('/empresas', $this->datos(['nit' => '900000001']))
            ->assertSessionHasErrors(['nit' => 'Ya existe una empresa con ese NIT.']);
        $this->assertSame(1, Company::count());

        $this->expectException(ValidationException::class);
        app(CompanyBootstrapper::class)->create($this->datos(['nit' => '900000001']), $admin);
    }

    public function test_sin_permiso_no_puede_crear(): void
    {
        $vendedor = $this->usuarioCon('Vendedor');

        $this->actingAs($vendedor)->withSession(['active_company_id' => $this->uno->id])
            ->get('/empresas/crear')->assertForbidden();
        $this->actingAs($vendedor)->withSession(['active_company_id' => $this->uno->id])
            ->post('/empresas', $this->datos())->assertForbidden();
        $this->assertSame(1, Company::count());
    }

    public function test_administrador_de_empresa_no_puede_crear_empresa(): void
    {
        $admin = $this->usuarioCon('Administrador');

        $this->actingAs($admin)->withSession(['active_company_id' => $this->uno->id])
            ->get('/empresas/crear')->assertForbidden();
        $this->actingAs($admin)->withSession(['active_company_id' => $this->uno->id])
            ->post('/empresas', $this->datos())->assertForbidden();
        $this->actingAs($admin)->withSession(['active_company_id' => $this->uno->id])
            ->get('/configuracion/empresa')->assertOk();
        $this->assertSame(1, Company::count());
    }
}
