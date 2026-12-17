<?php

namespace Tests\Feature\Multiempresa;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Role;
use App\Models\User;
use App\Services\Users\UserMerger;
use App\Support\CurrentCompany;
use App\Support\Multiempresa\Teams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** `usuarios:unificar` junta las cuentas de una misma persona (una por empresa) en una sola. */
class UnificarUsuariosTest extends TestCase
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
        Role::query()->delete();
        Role::create(['name' => 'Administrador', 'guard_name' => 'web', 'team_id' => null]);
        Role::create(['name' => 'Vendedor', 'guard_name' => 'web', 'team_id' => null]);
        foreach ([$this->uno->id, $this->dos->id] as $id) {
            Teams::copyTemplateRoles($id);
        }
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('app/unificar-plan.json'));
        CurrentCompany::set(null);
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        parent::tearDown();
    }

    private function usuario(int $companyId, array $attrs = [], ?string $rol = null): User
    {
        $user = User::factory()->create(['company_id' => $companyId, 'active' => true, ...$attrs]);
        if ($rol) {
            Teams::using($companyId, fn () => $user->assignRole(Teams::companyRole($rol, $companyId)));
        }

        return $user;
    }

    private function rolesEn(User $user, int $companyId): array
    {
        return Teams::using($companyId, fn () => $user->fresh()->getRoleNames()->all());
    }

    /** Escribe el plan con el comando y lo aplica. */
    private function planYAplicar(array $grupos = [], int $salida = 0): array
    {
        $this->artisan('usuarios:unificar', ['--plan' => true, '--grupo' => $grupos])->assertSuccessful();
        $plan = json_decode(file_get_contents(storage_path('app/unificar-plan.json')), true);
        $this->artisan('usuarios:unificar', ['--aplicar' => storage_path('app/unificar-plan.json')])->assertExitCode($salida);

        return $plan;
    }

    public function test_plan_agrupa_por_cedula(): void
    {
        $a = $this->usuario($this->uno->id, ['identification' => '1110', 'last_login_at' => now()->subDays(3)]);
        $b = $this->usuario($this->dos->id, ['identification' => ' 1110 ', 'last_login_at' => now()->subDay()]);
        $this->usuario($this->uno->id, ['identification' => '2220']);
        $this->usuario($this->uno->id, ['identification' => null]);
        $this->usuario($this->dos->id, ['identification' => '']);

        $plan = app(UserMerger::class)->plan();

        $this->assertCount(1, $plan['grupos']);
        $grupo = $plan['grupos'][0];
        $this->assertSame($b->id, $grupo['keep'], 'queda el que entró más recientemente');
        $this->assertSame([$a->id], $grupo['absorb']);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_column($grupo['usuarios'], 'id'));
        $this->assertArrayHasKey('referencias', $grupo['usuarios'][0]);

        $this->artisan('usuarios:unificar', ['--plan' => true])->assertSuccessful();
        $this->assertFileExists(storage_path('app/unificar-plan.json'));
        $this->assertSame(2, User::query()->where('active', true)->where('identification', 'like', '%1110%')->count(), '--plan no cambia nada');
    }

    public function test_sobreviviente_sin_ingresos_es_el_de_menor_id(): void
    {
        $a = $this->usuario($this->uno->id, ['identification' => '1110']);
        $this->usuario($this->dos->id, ['identification' => '1110']);

        $this->assertSame($a->id, app(UserMerger::class)->plan()['grupos'][0]['keep']);
    }

    public function test_unificar_mueve_referencias_sin_llave_foranea(): void
    {
        $keep = $this->usuario($this->uno->id, ['identification' => '1110', 'last_login_at' => now()]);
        $absorb = $this->usuario($this->dos->id, ['identification' => '1110']);
        $contactId = DB::table('contacts')->insertGetId(['company_id' => $this->dos->id, 'identification' => '800', 'name' => 'Cliente']);
        $sellerId = DB::table('sellers')->insertGetId(['company_id' => $this->dos->id, 'name' => 'Vendedor', 'user_id' => $absorb->id]);
        $invoiceId = DB::table('sales_documents')->insertGetId([
            'company_id' => $this->dos->id, 'type' => 'FV', 'number' => 1, 'name' => 'Factura', 'date' => '2026-12-01',
            'contact_id' => $contactId, 'seller_id' => $sellerId, 'created_by' => $absorb->id, 'annulled_by' => $absorb->id,
        ]);
        $auditId = DB::table('audit_logs')->insertGetId(['company_id' => $this->dos->id, 'user_id' => $absorb->id, 'event' => 'created']);

        $counts = app(UserMerger::class)->merge($keep->id, [$absorb->id]);

        $invoice = DB::table('sales_documents')->find($invoiceId);
        $this->assertSame($keep->id, (int) $invoice->created_by);
        $this->assertSame($keep->id, (int) $invoice->annulled_by);
        $this->assertSame($sellerId, (int) $invoice->seller_id);
        $this->assertSame($this->dos->id, (int) $invoice->company_id, 'la factura no cambia de empresa');
        $this->assertSame($keep->id, (int) DB::table('sellers')->where('id', $sellerId)->value('user_id'));
        $this->assertSame($keep->id, (int) DB::table('audit_logs')->where('id', $auditId)->value('user_id'));
        $this->assertSame(1, $counts['sales_documents.annulled_by']);
        $this->assertSame(1, $counts['audit_logs.user_id']);
        $this->assertContains('sales_documents.annulled_by', UserMerger::EXTRA_COLUMNS);
    }

    public function test_absorbido_queda_inactivo_y_libera_correo(): void
    {
        $keep = $this->usuario($this->uno->id, ['identification' => '1110', 'email' => 'ana@uno.com', 'last_login_at' => now()], 'Administrador');
        $absorb = $this->usuario($this->dos->id, ['identification' => '1110', 'email' => 'ana@dos.com', 'remember_token' => 'abc'], 'Vendedor');
        CompanyUser::where('user_id', $absorb->id)->update(['is_seller' => true, 'siigo_id' => 'S-9']);
        DB::table('sessions')->insert(['id' => 'sess-x', 'user_id' => $absorb->id, 'payload' => 'x', 'last_activity' => time()]);

        $this->planYAplicar();

        $absorb->refresh();
        $this->assertFalse($absorb->active);
        $this->assertSame("fusionado+{$absorb->id}@dos.com", $absorb->email);
        $this->assertNotSame('abc', $absorb->remember_token);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $absorb->id)->count());
        $this->assertSame([], $absorb->activeCompanyIds());
        $this->assertNotNull(User::find($absorb->id), 'nunca se borra un usuario');

        $keep->refresh();
        $this->assertSame([$this->uno->id, $this->dos->id], $keep->activeCompanyIds());
        $membresia = $keep->membershipIn($this->dos->id);
        $this->assertTrue($membresia->is_seller);
        $this->assertSame('S-9', $membresia->siigo_id);
        $this->assertSame(['Administrador'], $this->rolesEn($keep, $this->uno->id));
        $this->assertSame(['Vendedor'], $this->rolesEn($keep, $this->dos->id));
        $this->assertSame([], $this->rolesEn($absorb, $this->dos->id));
    }

    public function test_conflicto_misma_empresa_no_toca_el_grupo(): void
    {
        $a = $this->usuario($this->uno->id, ['identification' => '1110', 'email' => 'a@x.com']);
        $b = $this->usuario($this->uno->id, ['identification' => '1110', 'email' => 'b@x.com']);
        $c = $this->usuario($this->uno->id, ['identification' => '3330', 'last_login_at' => now()]);
        $d = $this->usuario($this->dos->id, ['identification' => '3330']);

        try {
            app(UserMerger::class)->merge($a->id, [$b->id]);
            $this->fail('debía fallar por conflicto');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Empresa Uno', $e->getMessage());
        }

        $this->planYAplicar([], 1);

        $this->assertTrue($b->fresh()->active, 'el grupo en conflicto queda igual');
        $this->assertSame('b@x.com', $b->fresh()->email);
        $this->assertSame([$this->uno->id], $b->fresh()->activeCompanyIds());
        $this->assertFalse($d->fresh()->active, 'los otros grupos sí se aplican');
        $this->assertSame([$this->uno->id, $this->dos->id], $c->fresh()->activeCompanyIds());
    }

    public function test_grupos_explicitos_sin_cedula_y_correo_nuevo(): void
    {
        $keep = $this->usuario($this->uno->id, ['email' => 'jose@uno.com']);
        $absorb = $this->usuario($this->dos->id, ['email' => 'Jose@Dos.com', 'last_login_at' => now()]);
        $otroA = $this->usuario($this->uno->id, ['identification' => '1110']);
        $otroB = $this->usuario($this->dos->id, ['identification' => '1110']);

        $plan = $this->planYAplicar(["{$keep->id}:{$absorb->id}@JOSE@dos.com", "{$otroB->id}:{$otroA->id}"]);

        $this->assertCount(2, $plan['grupos'], 'el grupo explícito reemplaza al de cédula con esos ids');
        $this->assertSame('jose@dos.com', $plan['grupos'][0]['email']);
        $this->assertSame('jose@dos.com', $keep->fresh()->email, 'toma el correo que tenía el absorbido');
        $this->assertSame("fusionado+{$absorb->id}@dos.com", $absorb->fresh()->email);
        $this->assertTrue($otroB->fresh()->active, 'keep explícito aunque no sea el de ingreso más reciente');
        $this->assertFalse($otroA->fresh()->active);
    }

    public function test_grupos_explicitos_invalidos(): void
    {
        $a = $this->usuario($this->uno->id);
        $b = $this->usuario($this->dos->id);

        $this->artisan('usuarios:unificar', ['--plan' => true, '--grupo' => ["{$a->id}:99999"]])->assertFailed();
        $this->artisan('usuarios:unificar', ['--plan' => true, '--grupo' => ["{$a->id}:{$b->id}", "{$b->id}:{$a->id}"]])->assertFailed();
        $this->artisan('usuarios:unificar', ['--plan' => true, '--grupo' => ['abc']])->assertFailed();
    }

    public function test_sobreviviente_conserva_su_contrasena(): void
    {
        $keep = $this->usuario($this->uno->id, ['identification' => '1110', 'password' => 'clave-del-que-queda', 'last_login_at' => now()]);
        $absorb = $this->usuario($this->dos->id, ['identification' => '1110', 'password' => 'clave-del-absorbido']);
        $hash = $keep->fresh()->password;

        app(UserMerger::class)->merge($keep->id, [$absorb->id]);

        $this->assertSame($hash, $keep->fresh()->password);
        $this->assertTrue(Hash::check('clave-del-que-queda', $keep->fresh()->password));
    }

    public function test_replanear_despues_de_unificar_no_forma_grupo(): void
    {
        $keep = $this->usuario($this->uno->id, ['identification' => '1110']);
        $absorb = $this->usuario($this->dos->id, ['identification' => '1110', 'last_login_at' => now()]);
        $this->planYAplicar(["{$keep->id}:{$absorb->id}"]);

        $this->assertSame([], app(UserMerger::class)->plan()['grupos'], 'el absorbido (inactivo) no vuelve a agruparse');
        $this->assertTrue($keep->fresh()->active);
    }

    public function test_inactivo_no_entra_en_grupos_por_cedula(): void
    {
        $this->usuario($this->uno->id, ['identification' => '1110', 'active' => false, 'last_login_at' => now()]);
        $this->usuario($this->dos->id, ['identification' => '1110']);

        $this->assertSame([], app(UserMerger::class)->plan()['grupos']);
    }

    public function test_grupo_explicito_con_keep_inactivo_se_rechaza(): void
    {
        $inactivo = $this->usuario($this->uno->id, ['active' => false]);
        $activo = $this->usuario($this->dos->id);

        $this->artisan('usuarios:unificar', ['--plan' => true, '--grupo' => ["{$inactivo->id}:{$activo->id}"]])
            ->expectsOutputToContain('inactivos o ya fueron unificados')
            ->assertFailed();
        $this->expectException(\InvalidArgumentException::class);
        app(UserMerger::class)->merge($inactivo->id, [$activo->id]);
    }

    public function test_plan_editado_con_keep_inactivo_no_aplica_nada(): void
    {
        $a = $this->usuario($this->uno->id, ['identification' => '1110', 'last_login_at' => now()]);
        $b = $this->usuario($this->dos->id, ['identification' => '1110']);
        $c = $this->usuario($this->uno->id, ['identification' => '2220', 'last_login_at' => now()]);
        $d = $this->usuario($this->dos->id, ['identification' => '2220']);
        $this->artisan('usuarios:unificar', ['--plan' => true])->assertSuccessful();
        $path = storage_path('app/unificar-plan.json');
        $plan = json_decode(file_get_contents($path), true);
        $this->assertCount(2, $plan['grupos']);
        $b->forceFill(['active' => false])->save();
        $plan['grupos'][0] = ['keep' => $b->id, 'absorb' => [$a->id], 'email' => null];
        file_put_contents($path, json_encode($plan));

        $this->artisan('usuarios:unificar', ['--aplicar' => $path])
            ->expectsOutputToContain('Plan inválido')
            ->assertFailed();

        $this->assertTrue($a->fresh()->active);
        $this->assertTrue($d->fresh()->active, 'el archivo entero se rechaza');
        $this->assertSame([$this->uno->id], $c->fresh()->activeCompanyIds());
    }
}
