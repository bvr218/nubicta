<?php

namespace Tests\Feature\Multiempresa;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Role;
use App\Models\User;
use App\Support\CurrentCompany;
use App\Support\Multiempresa\Teams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SuperadminTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::set(null);
        $this->company = Company::create([
            'nit' => '900000001',
            'business_name' => 'Empresa Uno',
            'municipality_code' => '73001',
            'department_code' => '73',
        ]);
        Role::create(['name' => 'Administrador', 'guard_name' => 'web', 'team_id' => $this->company->id]);
        Role::create(['name' => 'Vendedor', 'guard_name' => 'web', 'team_id' => $this->company->id]);
        $this->admin = User::factory()->create(['company_id' => $this->company->id]);
        Teams::using($this->company->id, fn () => $this->admin->assignRole('Administrador'));
    }

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        parent::tearDown();
    }

    public function test_admin_no_puede_ver_gestion_superadmin_ni_crear_empresa(): void
    {
        $this->actingAs($this->admin)->withSession(['active_company_id' => $this->company->id])
            ->get('/configuracion/superadmins')->assertForbidden();
        $this->actingAs($this->admin)->withSession(['active_company_id' => $this->company->id])
            ->get('/empresas/crear')->assertForbidden();

        $this->actingAs($this->admin)->withSession(['active_company_id' => $this->company->id])
            ->get('/configuracion')->assertOk()
            ->assertInertia(fn ($page) => $page->where('nav.config.General', fn ($groups) => collect($groups)
                ->flatMap(fn ($group) => $group['items'])
                ->doesntContain(fn ($item) => $item['label'] === 'Administrar superadmins')));
    }

    public function test_superadmin_accede_a_todas_las_empresas_sin_membresias(): void
    {
        $another = Company::create([
            'nit' => '900000002',
            'business_name' => 'Empresa Dos',
            'municipality_code' => '73001',
            'department_code' => '73',
        ]);
        $superadmin = User::factory()->create(['company_id' => null, 'active' => false]);
        $superadmin->forceFill(['is_superadmin' => true])->save();

        $this->actingAs($superadmin)->get('/configuracion/superadmins')->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Settings/Superadmins/Index')
                ->where('auth.companies.0.id', $another->id)
                ->where('auth.companies.1.id', $this->company->id)
                ->where('auth.create_company_url', '/empresas/crear')
                ->where('nav.config.General', fn ($groups) => collect($groups)
                    ->flatMap(fn ($group) => $group['items'])
                    ->contains(fn ($item) => $item['label'] === 'Administrar superadmins')));

        $this->assertSame(0, $superadmin->memberships()->count());
        $this->assertSame($this->company->id, CurrentCompany::id());
        $this->assertTrue(Teams::using($another->id, fn () => $superadmin->can('configuracion.empresa')));

        $this->post('/empresa-activa', ['company_id' => $another->id])->assertRedirect('/');
        $this->assertSame($another->id, CurrentCompany::id());
        $this->assertSame(0, $superadmin->fresh()->memberships()->count());
    }

    public function test_superadmin_inactivo_puede_iniciar_sesion(): void
    {
        $password = Str::password(32);
        $superadmin = User::factory()->create(['company_id' => null, 'active' => false, 'password' => $password]);
        $superadmin->forceFill(['is_superadmin' => true])->save();

        $this->post('/login', ['email' => $superadmin->email, 'password' => $password])
            ->assertRedirect('/');

        $this->assertAuthenticatedAs($superadmin);
    }

    public function test_admin_solo_ve_superadmin_si_es_miembro_y_su_desactivacion_es_local(): void
    {
        $superadmin = User::factory()->create(['company_id' => null]);
        $superadmin->forceFill(['is_superadmin' => true])->save();

        $this->actingAs($this->admin)->withSession(['active_company_id' => $this->company->id])
            ->get('/configuracion/usuarios')->assertOk()
            ->assertInertia(fn ($page) => $page->where('users.total', 1)->missing('users.data.0.is_superadmin'));

        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $superadmin->id, 'active' => true]);
        $this->actingAs($this->admin)->withSession(['active_company_id' => $this->company->id])
            ->delete("/configuracion/usuarios/{$superadmin->id}")->assertRedirect('/configuracion/usuarios');

        $this->assertFalse($superadmin->membershipIn($this->company->id)->fresh()->active);
        $this->assertTrue($superadmin->fresh()->active);
        $this->actingAs($superadmin)->withSession(['active_company_id' => $this->company->id])
            ->get('/')->assertOk();
    }

    public function test_admin_no_puede_cambiar_la_contrasena_de_un_superadmin_agregado(): void
    {
        $password = Str::password(32);
        $superadmin = User::factory()->create(['company_id' => null, 'password' => $password]);
        $superadmin->forceFill(['is_superadmin' => true])->save();
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $superadmin->id, 'active' => true]);
        $hash = $superadmin->fresh()->password;

        $this->actingAs($this->admin)->withSession(['active_company_id' => $this->company->id])
            ->put("/configuracion/usuarios/{$superadmin->id}", [
                'name' => $superadmin->name,
                'identification' => '',
                'email' => $superadmin->email,
                'phone' => '',
                'password' => Str::password(32),
                'is_seller' => false,
                'active' => true,
                'siigo_id' => '',
                'roles' => ['Vendedor'],
            ])->assertSessionHasErrors('password');

        $this->assertSame($hash, $superadmin->fresh()->password);
    }

    public function test_admin_agrega_superadmin_como_usuario_existente_sin_revelar_su_estado(): void
    {
        $password = Str::password(32);
        $superadmin = User::factory()->create(['company_id' => null, 'password' => $password]);
        $superadmin->forceFill(['is_superadmin' => true])->save();
        $hash = $superadmin->fresh()->password;

        $this->actingAs($this->admin)->withSession(['active_company_id' => $this->company->id])
            ->post('/configuracion/usuarios', [
                'email' => $superadmin->email,
                'roles' => ['Vendedor'],
                'confirm_existing' => true,
            ])->assertRedirect('/configuracion/usuarios');

        $this->assertTrue($superadmin->membershipIn($this->company->id)->active);
        $this->assertSame($hash, $superadmin->fresh()->password);
        $this->assertTrue($superadmin->fresh()->isSuperadmin());
        $this->assertTrue(Teams::using($this->company->id, fn () => $superadmin->fresh()->can('configuracion.empresa')));
    }

    public function test_admin_no_puede_marcar_un_usuario_nuevo_como_superadmin(): void
    {
        $password = Str::password(32);
        $email = Str::uuid().'@example.test';

        $this->actingAs($this->admin)->withSession(['active_company_id' => $this->company->id])
            ->post('/configuracion/usuarios', [
                'name' => 'Usuario nuevo',
                'email' => $email,
                'password' => $password,
                'is_superadmin' => true,
                'roles' => ['Vendedor'],
            ])->assertRedirect('/configuracion/usuarios');

        $user = User::query()->where('email', $email)->firstOrFail();
        $this->assertFalse($user->isSuperadmin());
    }

    public function test_panel_crea_cuenta_superadmin_y_muestra_su_clave_una_vez(): void
    {
        $superadmin = User::factory()->create(['company_id' => null]);
        $superadmin->forceFill(['is_superadmin' => true])->save();
        $email = Str::uuid().'@example.test';

        $this->actingAs($superadmin)->withSession(['active_company_id' => $this->company->id])
            ->post('/configuracion/superadmins', ['name' => 'Superadmin nuevo', 'email' => $email])
            ->assertRedirect();

        $created = User::query()->where('email', $email)->firstOrFail();
        $password = session('superadmin_password');
        $this->assertNotEmpty($password);
        $this->assertTrue(Hash::check($password, $created->password));
        $this->assertTrue($created->isSuperadmin());

        $this->get('/configuracion/superadmins')->assertOk()
            ->assertInertia(fn ($page) => $page->where('initialPassword', $password));
    }

    public function test_comando_promueve_cuenta_existente_sin_cambiar_su_contrasena(): void
    {
        $password = Str::password(32);
        $user = User::factory()->create(['password' => $password]);
        $hash = $user->password;

        $this->artisan('superadmins:crear')
            ->expectsQuestion('Correo electrónico del superadmin', $user->email)
            ->expectsOutputToContain('Su contraseña no fue modificada.')
            ->assertExitCode(0);

        $this->assertTrue($user->fresh()->isSuperadmin());
        $this->assertSame($hash, $user->fresh()->password);
        $this->assertSame(1, User::query()->where('email', $user->email)->count());
    }

    public function test_comando_crea_cuenta_nueva_y_muestra_una_contrasena_temporal(): void
    {
        $email = Str::uuid().'@example.test';

        $this->artisan('superadmins:crear')
            ->expectsQuestion('Correo electrónico del superadmin', $email)
            ->expectsQuestion('Nombre completo', 'Superadmin nuevo')
            ->expectsOutputToContain('Contraseña temporal (guárdala ahora):')
            ->assertExitCode(0);

        $user = User::query()->where('email', $email)->firstOrFail();
        $this->assertTrue($user->isSuperadmin());
        $this->assertNotEmpty($user->password);
        $this->assertNull($user->company_id);
    }
}
