<?php

namespace Tests\Feature\Multiempresa;

use App\Http\Middleware\RejectStaleCompany;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Contact;
use App\Models\Role;
use App\Models\User;
use App\Support\CurrentCompany;
use App\Support\Multiempresa\Teams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CambiarEmpresaTest extends TestCase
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
        // Plantilla de perfil, como en una instalación real (el aviso de 403 lista a los administradores).
        Role::create(['name' => 'Administrador', 'guard_name' => 'web', 'team_id' => null]);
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

    private function administradorEn(User $user, int ...$companyIds): void
    {
        foreach ($companyIds as $id) {
            Teams::using($id, fn () => $user->assignRole(Role::create(['name' => 'Administrador', 'guard_name' => 'web', 'team_id' => $id])));
        }
    }

    private function tercero(string $identificacion): array
    {
        return [
            'is_customer' => true, 'person_type' => 'juridica', 'identification_type' => '31', 'identification' => $identificacion,
            'business_name' => 'Cliente Prueba SAS', 'vat_responsible' => true, 'fiscal_responsibilities' => ['O-13'],
            'country_code' => 'CO', 'municipality_code' => '73001', 'department_code' => '73',
        ];
    }

    public function test_cambia_a_empresa_con_membresia(): void
    {
        $user = $this->usuario([$this->uno->id => true, $this->dos->id => true], $this->uno->id);

        $this->actingAs($user)->withSession(['active_company_id' => $this->uno->id])
            ->post('/empresa-activa', ['company_id' => $this->dos->id])
            ->assertRedirect('/')
            ->assertSessionHas('success', 'Ahora estás en Empresa Dos.');

        $this->assertSame($this->dos->id, session('active_company_id'));
        $this->assertSame($this->dos->id, (int) $user->fresh()->company_id);
        $this->assertNotNull($user->membershipIn($this->dos->id)->last_used_at);
        $this->get('/')->assertInertia(fn ($p) => $p->where('auth.company.id', $this->dos->id));
    }

    public function test_no_cambia_a_empresa_sin_membresia(): void
    {
        $tres = Company::create(['nit' => '900000003', 'business_name' => 'Empresa Tres', 'municipality_code' => '73001', 'department_code' => '73']);
        $user = $this->usuario([$this->uno->id => true, $this->dos->id => false], $this->uno->id);
        $this->actingAs($user)->withSession(['active_company_id' => $this->uno->id]);

        $this->post('/empresa-activa', ['company_id' => $tres->id])->assertForbidden();
        $this->post('/empresa-activa', ['company_id' => $this->dos->id])->assertForbidden();

        $this->assertSame($this->uno->id, session('active_company_id'));
        $this->assertSame($this->uno->id, (int) $user->fresh()->company_id);
    }

    public function test_post_con_empresa_vieja_es_rechazado(): void
    {
        $user = $this->usuario([$this->uno->id => true, $this->dos->id => true], $this->dos->id);
        $this->administradorEn($user, $this->uno->id, $this->dos->id);
        $this->actingAs($user)->withSession(['active_company_id' => $this->dos->id]);

        // La pestaña se abrió en Uno; la sesión ya está en Dos.
        $this->withHeader('X-Empresa', (string) $this->uno->id)->post('/terceros', $this->tercero('800000001'))
            ->assertStatus(409)
            ->assertSee(RejectStaleCompany::MESSAGE);
        $this->assertFalse(Contact::withoutGlobalScopes()->where('identification', '800000001')->exists());

        // Con la empresa correcta (o sin cabecera) sí se guarda, en la empresa activa.
        $this->withHeader('X-Empresa', (string) $this->dos->id)->post('/terceros', $this->tercero('800000002'))->assertSessionHasNoErrors();
        $this->assertSame($this->dos->id, (int) Contact::withoutGlobalScopes()->where('identification', '800000002')->value('company_id'));
        $this->withHeaders(['X-Empresa' => ''])->post('/terceros', $this->tercero('800000003'))->assertSessionHasNoErrors();
        $this->assertTrue(Contact::withoutGlobalScopes()->where('identification', '800000003')->exists());
    }

    public function test_peticion_json_con_empresa_vieja_es_rechazada(): void
    {
        $user = $this->usuario([$this->uno->id => true, $this->dos->id => true], $this->dos->id);
        $this->administradorEn($user, $this->uno->id, $this->dos->id);
        $this->actingAs($user)->withSession(['active_company_id' => $this->dos->id]);

        $this->withHeader('X-Empresa', (string) $this->uno->id)->postJson('/terceros', $this->tercero('800000004'))
            ->assertStatus(409)
            ->assertExactJson(['message' => 'Cambiaste de empresa en otra pestaña. Recarga la página antes de guardar.']);
        $this->assertFalse(Contact::withoutGlobalScopes()->where('identification', '800000004')->exists());

        // Las lecturas no se bloquean: al recargar llega la empresa nueva.
        $this->withHeader('X-Empresa', (string) $this->uno->id)->get('/')->assertOk()
            ->assertInertia(fn ($p) => $p->where('auth.company.id', $this->dos->id));
    }

    public function test_cambiar_empresa_y_salir_no_se_bloquean_con_empresa_vieja(): void
    {
        $user = $this->usuario([$this->uno->id => true, $this->dos->id => true], $this->dos->id);
        $this->actingAs($user)->withSession(['active_company_id' => $this->dos->id]);

        $this->withHeader('X-Empresa', (string) $this->uno->id)
            ->post('/empresa-activa', ['company_id' => $this->uno->id])->assertRedirect('/');
        $this->assertSame($this->uno->id, session('active_company_id'));

        $this->withHeader('X-Empresa', (string) $this->dos->id)->post('/logout')->assertRedirect();
        $this->assertGuest();
    }

    public function test_props_compartidos_listan_solo_empresas_activas(): void
    {
        $alfa = Company::create(['nit' => '900000003', 'business_name' => 'Alfa Comercial', 'municipality_code' => '73001', 'department_code' => '73']);
        $user = $this->usuario([$this->uno->id => true, $this->dos->id => false, $alfa->id => true], $this->uno->id);

        $this->actingAs($user)->get('/')->assertOk()->assertInertia(fn ($p) => $p
            ->where('auth.company', ['id' => $this->uno->id, 'name' => 'Empresa Uno', 'nit' => $this->uno->fullNit()])
            ->where('auth.companies', [
                ['id' => $alfa->id, 'name' => 'Alfa Comercial', 'nit' => $alfa->fullNit()],
                ['id' => $this->uno->id, 'name' => 'Empresa Uno', 'nit' => $this->uno->fullNit()],
            ])
            ->where('auth.create_company_url', null));
    }

    public function test_permisos_compartidos_son_los_de_la_empresa_activa(): void
    {
        $user = $this->usuario([$this->uno->id => true, $this->dos->id => true], $this->uno->id);
        $this->administradorEn($user, $this->uno->id);
        $this->actingAs($user)->withSession(['active_company_id' => $this->uno->id]);

        $this->get('/')->assertInertia(fn ($p) => $p->where('auth.user.is_admin', true)->where('auth.permissions', ['*']));

        $this->post('/empresa-activa', ['company_id' => $this->dos->id]);
        $this->get('/')->assertInertia(fn ($p) => $p->where('auth.user.is_admin', false)->where('auth.permissions', []));
    }

    public function test_salida_forzada_en_delete_usa_303(): void
    {
        $user = $this->usuario([$this->uno->id => false], $this->uno->id);

        $this->actingAs($user)->delete('/configuracion/impuestos/1')->assertStatus(303)->assertRedirect('/login');
        $this->assertGuest();
    }
}
