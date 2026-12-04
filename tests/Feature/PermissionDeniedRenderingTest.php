<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Company;
use App\Models\User;
use App\Support\CurrentCompany;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Todo 403 se explica en español, igual en web, Inertia y API. */
class PermissionDeniedRenderingTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::set(null); // la API de otra prueba deja la empresa fijada; evita FK viejas en el audit log
        $this->seed(RolesSeeder::class);
        $this->company = Company::create(['nit' => '5910463', 'business_name' => 'Empresa A', 'municipality_code' => '73001', 'department_code' => '73']);
    }

    /** Headers de una petición Inertia real, con la versión que espera el middleware. */
    private function inertiaHeaders(array $extra = []): array
    {
        $version = app(HandleInertiaRequests::class)->version(request());

        return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version] + $extra;
    }

    /** Auxiliar contable NO tiene ventas.crear pero sí ventas.ver. */
    private function auxiliar(): User
    {
        $user = User::factory()->create(['company_id' => $this->company->id, 'name' => 'Ana Auxiliar', 'active' => true]);
        $user->assignRole('Auxiliar contable');
        $this->user($this->company->id, 'Administrador', 'Laura Gómez');

        return $user;
    }

    private function user(int $companyId, string $role, string $name): User
    {
        $user = User::factory()->create(['company_id' => $companyId, 'name' => $name, 'active' => true]);
        $user->assignRole($role);

        return $user;
    }

    public function test_inertia_403_redirige_con_flash(): void
    {
        $aux = $this->auxiliar();

        $this->actingAs($aux)
            ->withHeaders($this->inertiaHeaders(['referer' => url('/ventas')]))
            ->get('/ventas/facturas/crear')
            ->assertRedirect('/ventas')
            ->assertSessionHas('permission_denied', fn ($v) => $v['permission'] === 'ventas.crear');
    }

    public function test_navegacion_directa_sin_referer_va_al_inicio(): void
    {
        $aux = $this->auxiliar();

        $this->actingAs($aux)
            ->withHeaders($this->inertiaHeaders())
            ->get('/ventas/facturas/crear')
            ->assertRedirect('/');
    }

    public function test_pagina_completa_muestra_403_en_espanol(): void
    {
        $aux = $this->auxiliar();

        $response = $this->actingAs($aux)->get('/ventas/facturas/crear');

        $response->assertStatus(403);
        $response->assertSee('No puedes crear en Ventas');
        $response->assertSee('Pedir permiso');
    }

    public function test_api_403_json_humano(): void
    {
        $aux = $this->auxiliar();
        DB::table('app_settings')->insert([
            'company_id' => $this->company->id,
            'key' => 'api',
            'value' => json_encode(['enabled' => true, 'scopes' => 'Lectura y escritura', 'allowed_ips' => '']),
        ]);
        $plain = 'llave-de-prueba-123';
        DB::table('api_tokens')->insert([
            'company_id' => $this->company->id,
            'user_id' => $aux->id,
            'name' => 'prueba',
            'token' => hash('sha256', $plain),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$plain}")
            ->postJson('/api/v1/facturas', []);

        $response->assertStatus(403);
        $response->assertJsonPath('permiso', 'ventas.crear');
        $this->assertStringStartsWith('No puedes crear en Ventas', $response->json('message'));
        $this->assertFalse($response->json('solicitable') === null);
    }

    public function test_403_generico(): void
    {
        $aux = $this->auxiliar();
        Route::middleware('web')->get('/__test_403_generico', fn () => abort(403));

        $response = $this->actingAs($aux)->get('/__test_403_generico');

        $response->assertStatus(403);
        $response->assertSee('No tienes permiso para hacer esto. Pídeselo al administrador de la empresa.');
    }

    public function test_autorizacion_con_status_propio_no_se_trata_como_permiso(): void
    {
        $aux = $this->auxiliar();
        Route::middleware('web')->get('/__test_denegado_404', function () {
            throw (new \Illuminate\Auth\Access\AuthorizationException('No existe'))->withStatus(404);
        });

        $response = $this->actingAs($aux)->get('/__test_denegado_404');

        $response->assertStatus(404);
        $response->assertDontSee('Pídeselo al administrador');
    }
}
