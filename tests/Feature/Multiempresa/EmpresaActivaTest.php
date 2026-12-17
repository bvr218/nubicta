<?php

namespace Tests\Feature\Multiempresa;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Role;
use App\Models\User;
use App\Services\Backup\BackupImporter;
use App\Support\CurrentCompany;
use App\Support\Multiempresa\Teams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class EmpresaActivaTest extends TestCase
{
    use RefreshDatabase;

    private Company $uno;

    private Company $dos;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::set(null);
        $this->uno = Company::create(['nit' => '900000001', 'business_name' => 'Empresa Uno', 'municipality_code' => '73001', 'department_code' => '73']);
        $this->dos = Company::create(['nit' => '900000002', 'business_name' => 'Empresa Dos', 'municipality_code' => '73001', 'department_code' => '73']);
    }

    /** Usuario con membresías en las empresas dadas (id => activa). */
    private function usuario(array $membresias, ?int $companyId = null): User
    {
        $user = User::factory()->create(['company_id' => $companyId, 'active' => true]);
        CompanyUser::where('user_id', $user->id)->delete();
        foreach ($membresias as $id => $activa) {
            CompanyUser::create(['company_id' => $id, 'user_id' => $user->id, 'active' => $activa]);
        }

        return $user;
    }

    public function test_entra_a_la_ultima_empresa_usada(): void
    {
        $password = Str::password(32);
        $user = $this->usuario([$this->uno->id => true, $this->dos->id => true], $this->dos->id);
        $user->forceFill(['password' => $password])->save();

        $this->post('/login', ['email' => $user->email, 'password' => $password])->assertRedirect('/');

        $this->get('/')->assertOk()
            ->assertInertia(fn ($p) => $p->where('auth.company.id', $this->dos->id));
        $this->assertSame($this->dos->id, session('active_company_id'));
        $this->assertNotNull($user->membershipIn($this->dos->id)->last_used_at);
    }

    public function test_membresia_inactiva_en_sesion_cae_a_otra_empresa(): void
    {
        $user = $this->usuario([$this->uno->id => false, $this->dos->id => true], $this->uno->id);

        $this->actingAs($user)->withSession(['active_company_id' => $this->uno->id]);

        $this->assertSame($this->dos->id, CurrentCompany::id());

        $this->get('/')->assertOk()->assertInertia(fn ($p) => $p->where('auth.company.id', $this->dos->id));
        $this->assertSame($this->dos->id, session('active_company_id'));
        $this->assertSame($this->dos->id, $user->fresh()->company_id);
    }

    public function test_primera_peticion_tras_restaurar_cierra_sesion_sin_escribir_en_el_usuario(): void
    {
        // Tras restaurar, el id de la sesión puede ser de otra persona: no se le escribe empresa ni último uso.
        $user = $this->usuario([$this->uno->id => true], $this->dos->id);
        Cache::forever(BackupImporter::epochKey(), 200);

        $this->actingAs($user)->withSession(['restore_epoch' => 100])->get('/')->assertRedirect('/login');

        $this->assertSame($this->dos->id, (int) $user->fresh()->company_id);
        $this->assertNull($user->membershipIn($this->uno->id)->last_used_at);
        $this->assertGuest();
    }

    public function test_cerrar_sesion_tras_restaurar_va_antes_de_resolver_la_empresa(): void
    {
        $web = app(\Illuminate\Contracts\Http\Kernel::class)->getMiddlewareGroups()['web'];

        $this->assertLessThan(
            array_search(\App\Http\Middleware\ResolveActiveCompany::class, $web, true),
            array_search(\App\Http\Middleware\LogoutAfterRestore::class, $web, true),
        );
    }

    public function test_sin_membresias_activas_cierra_sesion(): void
    {
        $user = $this->usuario([$this->uno->id => false], $this->uno->id);

        $this->actingAs($user)->get('/')
            ->assertRedirect('/login')
            ->assertSessionHas('error', 'Tu usuario no tiene acceso activo a ninguna empresa.');
        $this->assertGuest();
    }

    public function test_login_sin_membresias_activas_no_entra(): void
    {
        $password = Str::password(32);
        $user = $this->usuario([$this->uno->id => false], $this->uno->id);
        $user->forceFill(['password' => $password])->save();

        $this->post('/login', ['email' => $user->email, 'password' => $password])
            ->assertSessionHasErrors(['email' => 'Tu usuario no tiene acceso activo a ninguna empresa.']);
        $this->assertGuest();
    }

    public function test_activar_empresa_sin_membresia_es_rechazado(): void
    {
        $user = $this->usuario([$this->uno->id => true], $this->uno->id);

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        CurrentCompany::activate($user, $this->dos->id);
    }

    public function test_override_manda_sobre_la_sesion(): void
    {
        $user = $this->usuario([$this->uno->id => true, $this->dos->id => true], $this->uno->id);
        $this->actingAs($user)->withSession(['active_company_id' => $this->uno->id]);

        $this->assertSame($this->dos->id, CurrentCompany::using($this->dos->id, fn () => CurrentCompany::id()));
        $this->assertSame($this->uno->id, CurrentCompany::id());
    }

    public function test_permisos_no_se_cruzan_al_cambiar_equipo_en_el_mismo_proceso(): void
    {
        Permission::create(['name' => 'configuracion.usuarios', 'guard_name' => 'web']);
        Role::create(['name' => 'Administrador', 'guard_name' => 'web', 'team_id' => $this->uno->id])
            ->givePermissionTo('configuracion.usuarios');
        Role::create(['name' => 'Auxiliar contable', 'guard_name' => 'web', 'team_id' => $this->dos->id]);

        $user = $this->usuario([$this->uno->id => true, $this->dos->id => true], $this->uno->id);
        Teams::using($this->uno->id, fn () => $user->assignRole('Administrador'));
        Teams::using($this->dos->id, fn () => $user->assignRole('Auxiliar contable'));
        $this->actingAs($user);

        $this->assertTrue(Teams::using($this->uno->id, fn () => $user->can('configuracion.usuarios')));
        $this->assertFalse(Teams::using($this->dos->id, fn () => $user->can('configuracion.usuarios')));
        $this->assertTrue(Teams::using($this->uno->id, fn () => $user->can('configuracion.usuarios')));
    }
}
