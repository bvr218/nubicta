<?php

namespace Tests\Feature;

use App\Mail\PermissionRequestedMail;
use App\Models\Company;
use App\Models\PermissionRequest;
use App\Models\User;
use App\Services\Permissions\PermissionRequestService;
use App\Support\CurrentCompany;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** El botón "Pedir permiso" guarda la solicitud y avisa a los administradores de la empresa. */
class PermissionRequestTest extends TestCase
{
    use RefreshDatabase;

    private Company $companyA;

    private Company $companyB;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::set(null);
        $this->seed(RolesSeeder::class);
        $this->companyA = Company::create(['nit' => '5910463', 'business_name' => 'Empresa A', 'municipality_code' => '73001', 'department_code' => '73']);
        $this->companyB = Company::create(['nit' => '9001112', 'business_name' => 'Empresa B', 'municipality_code' => '73001', 'department_code' => '73']);
    }

    private function user(int $companyId, string $role, string $email): User
    {
        $user = User::factory()->create(['company_id' => $companyId, 'email' => $email, 'active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function service(): PermissionRequestService
    {
        return app(PermissionRequestService::class);
    }

    public function test_crea_solicitud_y_avisa_admins_de_su_empresa(): void
    {
        Mail::fake();
        $aux = $this->user($this->companyA->id, 'Auxiliar contable', 'aux-a@x.co');
        $this->user($this->companyA->id, 'Administrador', 'admin-a@x.co');
        $this->user($this->companyB->id, 'Administrador', 'admin-b@x.co');

        $this->actingAs($aux)->post('/permisos/solicitar', ['permission' => 'ventas.crear', 'url' => '/ventas/facturas/crear'])
            ->assertSessionHas('success');

        Mail::assertSent(PermissionRequestedMail::class, fn ($m) => $m->hasTo('admin-a@x.co'));
        Mail::assertNotSent(PermissionRequestedMail::class, fn ($m) => $m->hasTo('admin-b@x.co'));

        $row = PermissionRequest::where('user_id', $aux->id)->where('permission', 'ventas.crear')->first();
        $this->assertNotNull($row);
        $this->assertNotNull($row->notified_at);
    }

    public function test_limite_24h_no_reenvia(): void
    {
        Mail::fake();
        $aux = $this->user($this->companyA->id, 'Auxiliar contable', 'aux-a@x.co');
        $this->user($this->companyA->id, 'Administrador', 'admin-a@x.co');

        $first = $this->service()->request($aux, 'ventas.crear', '/ventas/facturas/crear');
        $second = $this->service()->request($aux, 'ventas.crear', '/ventas/facturas/crear');

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame('Ya le habíamos avisado al administrador; te avisará cuando lo active.', $second['message']);
        Mail::assertSent(PermissionRequestedMail::class, 1);
    }

    public function test_permiso_inexistente_422(): void
    {
        $aux = $this->user($this->companyA->id, 'Auxiliar contable', 'aux-a@x.co');

        $this->actingAs($aux)->postJson('/permisos/solicitar', ['permission' => 'hackear.todo'])
            ->assertStatus(422);
    }

    public function test_falla_correo_igual_guarda(): void
    {
        $aux = $this->user($this->companyA->id, 'Auxiliar contable', 'aux-a@x.co');
        $this->user($this->companyA->id, 'Administrador', 'admin-a@x.co');
        Mail::shouldReceive('mailer')->andThrow(new \RuntimeException('smtp caído'));

        $result = $this->service()->request($aux, 'ventas.crear', '/ventas/facturas/crear');

        $this->assertTrue($result['created']);
        $row = PermissionRequest::where('user_id', $aux->id)->where('permission', 'ventas.crear')->first();
        $this->assertNotNull($row);
        $this->assertNull($row->notified_at);
    }

    public function test_empresa_sin_admins(): void
    {
        Mail::fake();
        $aux = $this->user($this->companyA->id, 'Auxiliar contable', 'aux-a@x.co');

        $result = $this->service()->request($aux, 'ventas.crear', null);

        $this->assertTrue($result['created']);
        $this->assertDatabaseHas('permission_requests', ['user_id' => $aux->id, 'permission' => 'ventas.crear']);
    }

    public function test_explicar_endpoint(): void
    {
        $aux = $this->user($this->companyA->id, 'Auxiliar contable', 'aux-a@x.co');

        $response = $this->actingAs($aux)->getJson('/permisos/explicar?permiso=ventas.crear');

        $response->assertOk();
        $this->assertStringStartsWith('No puedes crear en Ventas', $response->json('message'));
    }

    public function test_reintenta_si_el_primer_aviso_fallo(): void
    {
        Mail::fake();
        $aux = $this->user($this->companyA->id, 'Auxiliar contable', 'aux-a@x.co');
        $this->user($this->companyA->id, 'Administrador', 'admin-a@x.co');

        // Un primer intento cuyo correo falló deja la fila pendiente SIN notificar (como en test_falla_correo_igual_guarda).
        PermissionRequest::create([
            'company_id' => $aux->company_id, 'user_id' => $aux->id, 'permission' => 'ventas.crear',
            'url' => '/x', 'status' => 'pendiente', 'notified_at' => null, 'created_at' => now(),
        ]);

        // El reintento NO debe quedar bloqueado por el límite de 24 h: nadie fue avisado todavía.
        $result = $this->service()->request($aux, 'ventas.crear', '/x');

        $this->assertTrue($result['created']);
        Mail::assertSent(PermissionRequestedMail::class);
        $this->assertNotNull(PermissionRequest::where('user_id', $aux->id)->latest('id')->first()->notified_at);
    }

    public function test_frecuencia_limitada_en_la_ruta(): void
    {
        Mail::fake();
        $aux = $this->user($this->companyA->id, 'Auxiliar contable', 'aux-a@x.co');

        $last = null;
        for ($i = 0; $i < 21; $i++) {
            $last = $this->actingAs($aux)->postJson('/permisos/solicitar', ['permission' => 'ventas.crear']);
        }

        $last->assertStatus(429);
    }
}
