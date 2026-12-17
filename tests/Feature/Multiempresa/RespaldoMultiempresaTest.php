<?php

namespace Tests\Feature\Multiempresa;

use App\Events\BackupRestored;
use App\Jobs\BuildCompanyBackup;
use App\Jobs\RestoreCompanyBackup;
use App\Models\Backup;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Role;
use App\Models\User;
use App\Services\Backup\BackupExporter;
use App\Services\Backup\BackupImporter;
use App\Services\Backup\CompanyBackupExporter;
use App\Services\Backup\CompanyBackupImporter;
use App\Support\CurrentCompany;
use App\Support\Multiempresa\Teams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use ZipArchive;

/** Copias de seguridad aisladas por empresa para cada empresa donde el usuario es administrador. */
class RespaldoMultiempresaTest extends TestCase
{
    use RefreshDatabase;

    private Company $uno;

    private Company $dos;

    private string $backupPassword;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backupPassword = bin2hex(random_bytes(16));
        CurrentCompany::set(null);
        Storage::fake('local');
        Storage::fake('public');
        config(['app.name' => 'Nubicta Prueba']);
        DB::table('departments')->insertOrIgnore(['code' => '73', 'name' => 'Tolima']);
        DB::table('municipalities')->insertOrIgnore(['code' => '73001', 'department_code' => '73', 'name' => 'Ibagué']);
        $this->uno = Company::create(['nit' => '900000001', 'business_name' => 'Empresa Uno', 'municipality_code' => '73001', 'department_code' => '73']);
        $this->dos = Company::create(['nit' => '900000002', 'business_name' => 'Empresa Dos', 'municipality_code' => '73001', 'department_code' => '73']);
        $plantilla = Role::create(['name' => 'Administrador', 'guard_name' => 'web', 'team_id' => null]);
        $vendedor = Role::create(['name' => 'Vendedor', 'guard_name' => 'web', 'team_id' => null]);
        Permission::create(['name' => 'configuracion.usuarios', 'guard_name' => 'web']);
        foreach ([$this->uno->id, $this->dos->id] as $id) {
            Role::create(['name' => 'Administrador', 'guard_name' => 'web', 'team_id' => $id, Teams::TEMPLATE => $plantilla->id]);
            Role::create(['name' => 'Vendedor', 'guard_name' => 'web', 'team_id' => $id, Teams::TEMPLATE => $vendedor->id]);
        }
    }

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        parent::tearDown();
    }

    private function usuario(array $membresias, array $attrs = []): User
    {
        $user = User::factory()->create(['company_id' => array_key_first($membresias), 'active' => true, ...$attrs]);
        CompanyUser::where('user_id', $user->id)->delete();
        foreach ($membresias as $id => $activa) {
            CompanyUser::create(['company_id' => $id, 'user_id' => $user->id, 'active' => $activa]);
        }

        return $user;
    }

    private function rolEn(User $user, int $companyId, string $rol): void
    {
        Teams::using($companyId, fn () => $user->assignRole(Role::query()->where('team_id', $companyId)->where('name', $rol)->first()));
    }

    private function enUno(User $user): static
    {
        return $this->actingAs($user)->withSession([CurrentCompany::SESSION_KEY => $this->uno->id]);
    }

    private function respaldar(): Backup
    {
        $backup = Backup::query()->create(['kind' => 'respaldo', 'label' => 'Manual']);
        app(BackupExporter::class)->export($backup, $this->backupPassword);

        return $backup->fresh();
    }

    private function zip(Backup $backup): ZipArchive
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($backup->path)));
        $zip->setPassword($this->backupPassword);

        return $zip;
    }

    public function test_descarga_de_respaldo_usa_el_nombre_de_la_empresa(): void
    {
        $admin = $this->usuario([$this->uno->id => true, $this->dos->id => true]);
        $this->rolEn($admin, $this->uno->id, 'Administrador');
        $this->uno->update(['trade_name' => 'Comercial Uno']);

        $backup = Backup::query()->create([
            'kind' => 'respaldo', 'status' => 'listo', 'path' => 'backups/respaldo.zip',
            'company_id' => $this->uno->id, 'user_id' => $admin->id, 'user_name' => $admin->name,
        ]);
        Storage::disk('local')->put($backup->path, 'zip');

        $filename = 'comercial-uno-respaldo-'.$backup->created_at->format('Ymd-His').'-'.$backup->id.'.zip';
        $this->enUno($admin)->get("/configuracion/respaldos/{$backup->id}/descargar")->assertDownload($filename);

        $this->uno->update([
            'trade_name' => null, 'person_type' => 'natural', 'first_name' => 'Ana', 'last_name' => 'Pérez',
        ]);
        $backup = Backup::query()->create([
            'kind' => 'respaldo', 'status' => 'listo', 'path' => 'backups/respaldo-natural.zip',
            'company_id' => $this->uno->id, 'user_id' => $admin->id, 'user_name' => $admin->name,
        ]);
        Storage::disk('local')->put($backup->path, 'zip');

        $filename = 'ana-perez-respaldo-'.$backup->created_at->format('Ymd-His').'-'.$backup->id.'.zip';
        $this->enUno($admin)->get("/configuracion/respaldos/{$backup->id}/descargar")->assertDownload($filename);
    }

    public function test_admin_puede_descargar_desde_el_historial_un_respaldo_de_otra_empresa_admin(): void
    {
        $admin = $this->usuario([$this->uno->id => true, $this->dos->id => true]);
        $this->rolEn($admin, $this->uno->id, 'Administrador');
        $this->rolEn($admin, $this->dos->id, 'Administrador');
        $backup = Backup::query()->create([
            'kind' => 'respaldo',
            'status' => 'listo',
            'path' => 'backups/empresa-dos.zip',
            'company_id' => $this->dos->id,
            'user_id' => $admin->id,
            'user_name' => $admin->name,
        ]);
        Storage::disk('local')->put($backup->path, 'zip');

        $filename = 'empresa-dos-respaldo-'.$backup->created_at->format('Ymd-His').'-'.$backup->id.'.zip';
        $this->enUno($admin)->get("/configuracion/respaldos/{$backup->id}/descargar")->assertDownload($filename);
    }

    public function test_respaldo_manual_muestra_el_nombre_de_la_empresa(): void
    {
        Queue::fake();
        $admin = $this->usuario([$this->uno->id => true]);
        $this->rolEn($admin, $this->uno->id, 'Administrador');

        $this->enUno($admin)->post('/configuracion/respaldos', [
            'company_ids' => [$this->uno->id],
            'password' => $this->backupPassword, 'password_confirmation' => $this->backupPassword,
        ])->assertRedirect();

        $backup = Backup::query()->firstOrFail();
        $this->assertSame('Manual de Empresa Uno', $backup->label);
        $this->assertSame($this->uno->id, (int) $backup->company_id);
    }

    public function test_admin_selecciona_varias_empresas_y_crea_un_respaldo_por_empresa(): void
    {
        Queue::fake();
        $admin = $this->usuario([$this->uno->id => true, $this->dos->id => true]);
        $this->rolEn($admin, $this->uno->id, 'Administrador');
        $this->rolEn($admin, $this->dos->id, 'Administrador');

        $this->enUno($admin)->get('/configuracion/respaldos')->assertOk()->assertInertia(
            fn ($page) => $page->where('currentCompanyId', $this->uno->id)->has('backupCompanies', 2)
        );

        $this->enUno($admin)->post('/configuracion/respaldos', [
            'company_ids' => [$this->uno->id, $this->dos->id],
            'password' => $this->backupPassword,
            'password_confirmation' => $this->backupPassword,
        ])->assertRedirect();

        $backups = Backup::query()->where('kind', 'respaldo')->orderBy('company_id')->get();
        $this->assertCount(2, $backups);
        $this->assertSame([$this->uno->id, $this->dos->id], $backups->pluck('company_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(['Manual de Empresa Uno', 'Manual de Empresa Dos'], $backups->pluck('label')->all());
        Queue::assertPushed(BuildCompanyBackup::class, fn (BuildCompanyBackup $job) => $job->companyId === $this->uno->id && $job->password === $this->backupPassword);
        Queue::assertPushed(BuildCompanyBackup::class, fn (BuildCompanyBackup $job) => $job->companyId === $this->dos->id && $job->password === $this->backupPassword);
        Queue::assertPushed(BuildCompanyBackup::class, 2);
        $this->enUno($admin)->get('/configuracion/respaldos')->assertOk()->assertInertia(
            fn ($page) => $page->has('backups', 2)
        );
    }

    public function test_job_respalda_otra_empresa_aunque_no_sea_la_company_id_principal_del_usuario(): void
    {
        $admin = $this->usuario([$this->uno->id => true, $this->dos->id => true]);
        $this->rolEn($admin, $this->uno->id, 'Administrador');
        $this->rolEn($admin, $this->dos->id, 'Administrador');
        $backup = Backup::query()->create([
            'kind' => 'respaldo',
            'company_id' => $this->dos->id,
            'user_id' => $admin->id,
            'user_name' => $admin->name,
        ]);
        $exporter = \Mockery::mock(CompanyBackupExporter::class);
        $exporter->shouldReceive('exportForCompany')->once()->withArgs(
            fn (Backup $queuedBackup, string $password, int $companyId) => $queuedBackup->is($backup)
                && $password === $this->backupPassword
                && $companyId === $this->dos->id
        );

        (new BuildCompanyBackup($backup->id, $this->backupPassword, $this->dos->id))->handle($exporter);

        $this->assertSame('procesando', $backup->fresh()->status);
    }

    public function test_no_se_puede_incluir_una_empresa_donde_no_es_administrador(): void
    {
        Queue::fake();
        $admin = $this->usuario([$this->uno->id => true, $this->dos->id => true]);
        $this->rolEn($admin, $this->uno->id, 'Administrador');
        $this->rolEn($admin, $this->dos->id, 'Vendedor');

        $this->enUno($admin)->post('/configuracion/respaldos', [
            'company_ids' => [$this->uno->id, $this->dos->id],
            'password' => $this->backupPassword,
            'password_confirmation' => $this->backupPassword,
        ])->assertSessionHasErrors('company_ids');

        $this->assertSame(0, Backup::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_respaldo_automatico_muestra_el_nombre_de_la_empresa_y_se_marca_si_falla(): void
    {
        $admin = $this->usuario([$this->uno->id => true]);
        $restore = Backup::query()->create([
            'kind' => 'restaurar', 'status' => 'pendiente', 'label' => 'Respaldo de Empresa Uno',
            'path' => 'imports/restaurar.zip', 'company_id' => $this->uno->id, 'user_id' => $admin->id, 'user_name' => $admin->name,
        ]);
        Storage::disk('local')->put($restore->path, 'zip');

        $exporter = \Mockery::mock(CompanyBackupExporter::class);
        $exporter->shouldReceive('exportForCompany')->once()->withArgs(
            fn (Backup $backup, string $password, int $companyId) => $backup->label === 'Automático antes de restaurar de Empresa Uno'
                && $password === $this->backupPassword
                && $companyId === $this->uno->id
        );
        $importer = \Mockery::mock(CompanyBackupImporter::class);
        $importer->shouldReceive('inspectForCompany')->once()->andReturn([]);
        $importer->shouldReceive('importForCompany')->once();

        $job = new RestoreCompanyBackup($restore->id, $this->backupPassword, $this->uno->id, $admin->id, bin2hex(random_bytes(16)));
        $job->handle($exporter, $importer);

        $safety = Backup::query()->where('kind', 'respaldo')->firstOrFail();
        $this->assertSame('Automático antes de restaurar de Empresa Uno', $safety->label);

        $job->failed(new \RuntimeException('fallo de prueba'));
        $this->assertSame('error', $safety->fresh()->status);
    }

    public function test_restaurar_respaldo_de_empresa_no_duplica_el_rol_del_restaurador(): void
    {
        Event::fake([BackupRestored::class]);
        $admin = $this->usuario([$this->uno->id => true], ['email' => 'admin@empresa.test']);
        $this->rolEn($admin, $this->uno->id, 'Administrador');

        $backup = Backup::query()->create([
            'kind' => 'respaldo', 'label' => 'Manual', 'company_id' => $this->uno->id, 'user_id' => $admin->id, 'user_name' => $admin->name,
        ]);
        app(CompanyBackupExporter::class)->exportForCompany($backup, $this->backupPassword, $this->uno->id);
        $this->assertSame('listo', $backup->fresh()->status);

        $restore = Backup::query()->create([
            'kind' => 'restaurar', 'status' => 'pendiente', 'label' => 'Restaurar prueba',
            'path' => $backup->path, 'company_id' => $this->uno->id, 'user_id' => $admin->id, 'user_name' => $admin->name,
        ]);
        app(CompanyBackupImporter::class)->importForCompany(
            $restore,
            Storage::disk('local')->path($backup->path),
            $this->backupPassword,
            $admin,
            bin2hex(random_bytes(16)),
            $this->uno->id,
        );

        $restoredAdmin = User::query()->where('email', 'admin@empresa.test')->where('company_id', $this->uno->id)->firstOrFail();
        $assignments = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', $restoredAdmin->getMorphClass())
            ->where('model_has_roles.model_id', $restoredAdmin->id)
            ->where('model_has_roles.team_id', $this->uno->id)
            ->where('roles.name', 'Administrador')
            ->get(['model_has_roles.role_id', 'roles.team_id']);

        $this->assertCount(1, $assignments);
        $this->assertSame($this->uno->id, (int) $assignments->first()->team_id);
    }

    /** @return list<array<string, mixed>> */
    private function filas(ZipArchive $zip, string $table): array
    {
        $lines = array_filter(explode("\n", (string) $zip->getFromName("data/$table.jsonl")));

        return array_values(array_map(fn ($l) => json_decode($l, true), $lines));
    }

    public function test_admin_de_una_sola_empresa_solo_puede_respaldar_esa_empresa(): void
    {
        Queue::fake();
        $admin = $this->usuario([$this->uno->id => true, $this->dos->id => true]);
        $this->rolEn($admin, $this->uno->id, 'Administrador');
        $this->rolEn($admin, $this->dos->id, 'Vendedor');

        $this->enUno($admin)->get('/configuracion/respaldos')->assertOk()->assertInertia(
            fn ($page) => $page->where('currentCompanyId', $this->uno->id)->has('backupCompanies', 1)
        );
        $this->enUno($admin)->post('/configuracion/respaldos', [
            'company_ids' => [$this->dos->id],
            'password' => $this->backupPassword,
            'password_confirmation' => $this->backupPassword,
        ])->assertSessionHasErrors('company_ids');
        $this->assertSame(0, Backup::query()->count());
        $this->assertFalse(Teams::isAdminEverywhere($admin));
        $this->enUno($admin)->post('/configuracion/respaldos', [
            'company_ids' => [$this->uno->id],
            'password' => $this->backupPassword,
            'password_confirmation' => $this->backupPassword,
        ])->assertRedirect();
        $this->assertSame($this->uno->id, (int) Backup::query()->value('company_id'));

        // Administrador en las dos pero sin membresía activa en una: tampoco.
        $inactivo = $this->usuario([$this->uno->id => true, $this->dos->id => false]);
        $this->rolEn($inactivo, $this->uno->id, 'Administrador');
        $this->rolEn($inactivo, $this->dos->id, 'Administrador');
        $this->assertFalse(Teams::isAdminEverywhere($inactivo));

        // Con una tercera empresa donde no está, deja de serlo aunque administre las otras dos.
        $todo = $this->usuario([$this->uno->id => true, $this->dos->id => true]);
        $this->rolEn($todo, $this->uno->id, 'Administrador');
        $this->rolEn($todo, $this->dos->id, 'Administrador');
        $this->assertTrue(Teams::isAdminEverywhere($todo));
        $this->enUno($todo)->get('/configuracion/respaldos')->assertOk();

        Company::create(['nit' => '900000003', 'business_name' => 'Empresa Tres', 'municipality_code' => '73001', 'department_code' => '73']);
        $this->assertFalse(Teams::isAdminEverywhere($todo->fresh()));
    }

    public function test_respaldo_incluye_membresias_y_roles_por_empresa(): void
    {
        $persona = $this->usuario([$this->uno->id => true, $this->dos->id => false]);
        CompanyUser::where(['user_id' => $persona->id, 'company_id' => $this->uno->id])->update(['is_seller' => true, 'siigo_id' => 'S-1']);
        $this->rolEn($persona, $this->uno->id, 'Vendedor');
        $this->rolEn($persona, $this->dos->id, 'Administrador');
        Teams::using($this->dos->id, fn () => $persona->givePermissionTo('configuracion.usuarios'));

        $backup = $this->respaldar();

        $this->assertStringStartsWith('backups/nubicta-prueba-respaldo-', $backup->path);
        $zip = $this->zip($backup);
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        $this->assertSame((int) config('backup.format'), $manifest['format']);
        $this->assertSame('Nubicta Prueba', $manifest['installation']);
        $this->assertEqualsCanonicalizing(['Empresa Uno', 'Empresa Dos'], array_column($manifest['companies'], 'name'));

        foreach (['company_id', 'user_id', 'active', 'is_seller', 'siigo_id', 'last_used_at'] as $col) {
            $this->assertContains($col, $manifest['tables']['company_user']['columns']);
        }
        $this->assertContains('team_id', $manifest['tables']['roles']['columns']);
        $this->assertContains(Teams::TEMPLATE, $manifest['tables']['roles']['columns']);
        $this->assertContains('team_id', $manifest['tables']['model_has_roles']['columns']);
        $this->assertContains('team_id', $manifest['tables']['model_has_permissions']['columns']);

        $membresias = collect($this->filas($zip, 'company_user'))->where('user_id', $persona->id)->keyBy('company_id');
        $this->assertSame(1, (int) $membresias[$this->uno->id]['active']);
        $this->assertSame(1, (int) $membresias[$this->uno->id]['is_seller']);
        $this->assertSame('S-1', $membresias[$this->uno->id]['siigo_id']);
        $this->assertSame(0, (int) $membresias[$this->dos->id]['active']);

        $roles = collect($this->filas($zip, 'roles'))->keyBy('id');
        $asignados = collect($this->filas($zip, 'model_has_roles'))->where('model_id', $persona->id)
            ->map(fn ($r) => [(int) $r['team_id'], $roles[$r['role_id']]['name'], (int) $roles[$r['role_id']]['team_id']])->values()->all();
        $this->assertEqualsCanonicalizing([[$this->uno->id, 'Vendedor', $this->uno->id], [$this->dos->id, 'Administrador', $this->dos->id]], $asignados);
        $copia = $roles->first(fn ($r) => $r['team_id'] == $this->dos->id && $r['name'] === 'Administrador');
        $this->assertSame((int) $roles->first(fn ($r) => $r['team_id'] === null && $r['name'] === 'Administrador')['id'], (int) $copia[Teams::TEMPLATE]);

        $permisos = collect($this->filas($zip, 'model_has_permissions'))->where('model_id', $persona->id)->values();
        $this->assertCount(1, $permisos);
        $this->assertSame($this->dos->id, (int) $permisos[0]['team_id']);
        $zip->close();
    }

    public function test_restaurar_deja_al_restaurador_admin_en_todas(): void
    {
        $otherPassword = bin2hex(random_bytes(16));
        $otro = $this->usuario([$this->uno->id => true, $this->dos->id => true], [
            'email' => 'otro@test.co', 'name' => 'Otra Persona', 'identification' => '111', 'password' => Hash::make($otherPassword),
        ]);
        $this->rolEn($otro, $this->uno->id, 'Administrador');
        $this->rolEn($otro, $this->dos->id, 'Administrador');
        // En el respaldo, quien restaurará solo es vendedor de la empresa Uno.
        $jefe = $this->usuario([$this->uno->id => true], ['email' => 'jefe@test.co', 'password' => Hash::make(bin2hex(random_bytes(16)))]);
        $this->rolEn($jefe, $this->uno->id, 'Vendedor');
        $otroEnRespaldo = (array) DB::table('users')->where('id', $otro->id)->first();

        $backup = $this->respaldar();
        $zipPath = Storage::disk('local')->path($backup->path);

        // Después del respaldo el jefe pasó a administrar todo y cambió su contraseña.
        $this->rolEn($jefe, $this->dos->id, 'Administrador');
        CompanyUser::create(['company_id' => $this->dos->id, 'user_id' => $jefe->id, 'active' => true]);
        $newPassword = bin2hex(random_bytes(16));
        $jefe->forceFill(['password' => Hash::make($newPassword)])->save();

        $restore = Backup::query()->create(['kind' => 'restaurar', 'label' => 'x']);
        app(BackupImporter::class)->import($restore, $zipPath, $this->backupPassword, $jefe->fresh(), $newPassword);

        $jefe = User::query()->where('email', 'jefe@test.co')->firstOrFail();
        $this->assertTrue(Hash::check($newPassword, $jefe->password));
        foreach ([$this->uno->id, $this->dos->id] as $id) {
            $this->assertTrue($jefe->belongsToCompany($id), "membresía activa en $id");
            $roles = DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where(['model_has_roles.model_id' => $jefe->id, 'model_has_roles.team_id' => $id])->pluck('roles.team_id', 'roles.name');
            $this->assertSame($id, (int) $roles['Administrador'], "Administrador copia de la empresa $id");
        }
        $this->assertSame(0, DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_id', $jefe->id)->whereNull('roles.team_id')->count(), 'nunca la plantilla');
        $this->assertTrue(Teams::isAdminEverywhere($jefe));

        // Los demás quedan como en el respaldo: ni nombre, ni correo, ni contraseña, ni membresías cambian.
        $otroDespues = (array) DB::table('users')->where('id', $otro->id)->first();
        foreach (['name', 'email', 'identification', 'password', 'active', 'company_id'] as $col) {
            $this->assertSame($otroEnRespaldo[$col], $otroDespues[$col], $col);
        }
        $this->assertTrue(Hash::check($otherPassword, $otroDespues['password']));
        $this->assertSame([$this->uno->id, $this->dos->id], User::find($otro->id)->activeCompanyIds());
        $this->assertSame('listo', $restore->fresh()->status);
    }

    public function test_restaurar_con_restaurador_que_no_estaba_en_el_respaldo(): void
    {
        $otro = $this->usuario([$this->uno->id => true, $this->dos->id => true], ['email' => 'otro@test.co']);
        $this->rolEn($otro, $this->uno->id, 'Administrador');
        $backup = $this->respaldar();

        $newPassword = bin2hex(random_bytes(16));
        $nuevo = $this->usuario([$this->uno->id => true], ['email' => 'nuevo@test.co', 'password' => Hash::make($newPassword)]);
        $restore = Backup::query()->create(['kind' => 'restaurar', 'label' => 'x']);
        app(BackupImporter::class)->import($restore, Storage::disk('local')->path($backup->path), $this->backupPassword, $nuevo, $newPassword);

        $nuevo = User::query()->where('email', 'nuevo@test.co')->firstOrFail();
        $this->assertTrue(Hash::check($newPassword, $nuevo->password));
        $this->assertSame([$this->uno->id, $this->dos->id], $nuevo->activeCompanyIds());
        $this->assertTrue(Teams::isAdminEverywhere($nuevo));
    }

    /**
     * Respaldo formato 1 (antes de varias empresas): roles sin equipo, asignaciones sin team_id, sin company_user;
     * la empresa de cada usuario es users.company_id. Se arma con el exportador y se le quita lo de equipos.
     *
     * @param  array<string, array{0:int,1:string,2?:bool}>  $usuarios  correo => [empresa, rol plantilla, activo]
     * @param  array<string, string>  $directos  correo => permiso directo
     */
    private function respaldoViejo(array $usuarios, array $directos = []): string
    {
        $morph = (new User)->getMorphClass();
        foreach ($usuarios as $correo => $u) {
            $user = User::factory()->create(['email' => $correo, 'company_id' => $u[0], 'active' => $u[2] ?? true, 'password' => Hash::make(bin2hex(random_bytes(16)))]);
            $roleId = Role::query()->whereNull('team_id')->where('name', $u[1])->value('id');
            DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $morph, 'model_id' => $user->id, 'team_id' => 0]);
            if (isset($directos[$correo])) {
                $permId = Permission::query()->where('name', $directos[$correo])->value('id');
                DB::table('model_has_permissions')->insert(['permission_id' => $permId, 'model_type' => $morph, 'model_id' => $user->id, 'team_id' => 0]);
            }
        }
        $backup = $this->respaldar();
        $zip = $this->zip($backup);
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        $templates = collect($this->filas($zip, 'roles'))->whereNull('team_id')->pluck('id')->all();
        $sinEquipo = fn (array $cols) => array_values(array_diff($cols, ['team_id', Teams::TEMPLATE]));
        $reescribir = function (string $table, callable $filtro) use ($zip, &$manifest, $sinEquipo) {
            $rows = array_values(array_filter($this->filas($zip, $table), $filtro));
            $rows = array_map(fn ($r) => array_diff_key($r, ['team_id' => 1, Teams::TEMPLATE => 1]), $rows);
            $zip->addFromString("data/$table.jsonl", implode('', array_map(fn ($r) => json_encode($r)."\n", $rows)));
            $zip->setEncryptionName("data/$table.jsonl", ZipArchive::EM_AES_256, $this->backupPassword);
            $manifest['tables'][$table] = ['rows' => count($rows), 'columns' => $sinEquipo($manifest['tables'][$table]['columns'])];
        };
        $reescribir('roles', fn ($r) => $r['team_id'] === null);
        $reescribir('role_has_permissions', fn ($r) => in_array($r['role_id'], $templates));
        $reescribir('model_has_roles', fn ($r) => true);
        $reescribir('model_has_permissions', fn ($r) => true);
        $zip->deleteName('data/company_user.jsonl');
        unset($manifest['tables']['company_user'], $manifest['installation'], $manifest['companies']);
        $manifest['format'] = 1;
        $manifest['company'] = ['name' => 'Empresa Uno', 'nit' => '900000001'];
        $zip->addFromString('manifest.json', json_encode($manifest));
        $zip->setEncryptionName('manifest.json', ZipArchive::EM_AES_256, $this->backupPassword);
        $zip->close();

        return Storage::disk('local')->path($backup->path);
    }

    /** @return list<array{0:string,1:int,2:?int}> [rol, team del rol, plantilla] de lo que el usuario tiene en la empresa */
    private function rolesDe(int $userId, int $companyId): array
    {
        return DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where(['model_has_roles.model_id' => $userId, 'model_has_roles.team_id' => $companyId])
            ->get(['roles.name', 'roles.team_id', 'roles.'.Teams::TEMPLATE.' as tpl'])
            ->map(fn ($r) => [$r->name, (int) $r->team_id, $r->tpl === null ? null : (int) $r->tpl])->sortBy(0)->values()->all();
    }

    public function test_restaurar_respaldo_de_antes_de_varias_empresas(): void
    {
        Permission::create(['name' => 'ventas.ver', 'guard_name' => 'web']);
        Permission::create(['name' => 'reportes.ver', 'guard_name' => 'web']);
        $vendedor = Role::query()->whereNull('team_id')->where('name', 'Vendedor')->first();
        $vendedor->givePermissionTo('ventas.ver');
        // La base vieja no tenía copias por empresa.
        Role::query()->whereNotNull('team_id')->delete();

        $path = $this->respaldoViejo([
            'ana@test.co' => [$this->uno->id, 'Vendedor'],
            'beto@test.co' => [$this->dos->id, 'Vendedor'],
            'carla@test.co' => [$this->dos->id, 'Administrador'],
            'dan@test.co' => [$this->uno->id, 'Vendedor', false],
            'jefe@test.co' => [$this->uno->id, 'Vendedor'],
        ], ['beto@test.co' => 'reportes.ver']);

        // Hoy: otras membresías y roles que el respaldo debe reemplazar.
        foreach ([$this->uno->id, $this->dos->id] as $id) {
            Teams::copyTemplateRoles($id);
        }
        $intruso = $this->usuario([$this->uno->id => true, $this->dos->id => true], ['email' => 'intruso@test.co']);
        $jefe = User::query()->where('email', 'jefe@test.co')->firstOrFail();
        $newPassword = bin2hex(random_bytes(16));
        $jefe->forceFill(['password' => Hash::make($newPassword)])->save();

        $restore = Backup::query()->create(['kind' => 'restaurar', 'label' => 'x']);
        app(BackupImporter::class)->import($restore, $path, $this->backupPassword, $jefe->fresh(), $newPassword);
        $this->assertSame('listo', $restore->fresh()->status);

        $id = fn (string $correo) => (int) User::query()->where('email', $correo)->value('id');
        $plantilla = fn (string $rol) => (int) Role::query()->whereNull('team_id')->where('name', $rol)->value('id');
        $uno = $this->uno->id;
        $dos = $this->dos->id;

        // Cada uno queda con su rol en su empresa, por la copia de esa empresa, y con su membresía.
        $this->assertSame([['Vendedor', $uno, $plantilla('Vendedor')]], $this->rolesDe($id('ana@test.co'), $uno));
        $this->assertSame([['Vendedor', $dos, $plantilla('Vendedor')]], $this->rolesDe($id('beto@test.co'), $dos));
        $this->assertSame([['Administrador', $dos, $plantilla('Administrador')]], $this->rolesDe($id('carla@test.co'), $dos));
        $this->assertSame([], $this->rolesDe($id('ana@test.co'), $dos));
        $this->assertSame([$uno], User::find($id('ana@test.co'))->activeCompanyIds());
        $this->assertSame([$dos], User::find($id('beto@test.co'))->activeCompanyIds());
        $this->assertSame([], User::find($id('dan@test.co'))->activeCompanyIds());
        $this->assertFalse((bool) User::find($id('dan@test.co'))->membershipIn($uno)->active);

        // Permisos del rol (copiados a la copia) y permiso directo en la empresa del usuario.
        $this->assertTrue(Teams::forUserIn(User::find($id('ana@test.co')), $uno, fn (User $u) => $u->hasPermissionTo('ventas.ver')));
        $beto = User::find($id('beto@test.co'));
        $this->assertTrue(Teams::forUserIn($beto, $dos, fn (User $u) => $u->hasPermissionTo('ventas.ver') && $u->hasPermissionTo('reportes.ver')));
        $this->assertSame($dos, (int) DB::table('model_has_permissions')->where('model_id', $beto->id)->value('team_id'));

        // Nadie queda en una plantilla ni con team_id 0; lo de hoy desaparece.
        $this->assertSame(0, DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')->whereNull('roles.team_id')->count());
        $this->assertSame(0, DB::table('model_has_roles')->where('team_id', 0)->count());
        $this->assertNull(User::query()->where('email', 'intruso@test.co')->first());
        $this->assertSame(0, CompanyUser::query()->where('user_id', $intruso->id)->count());

        // Quien restaura: su contraseña de ahora, administrador en las dos y conserva su rol de antes.
        $jefe = User::query()->where('email', 'jefe@test.co')->firstOrFail();
        $this->assertTrue(Hash::check($newPassword, $jefe->password));
        $this->assertTrue(Teams::isAdminEverywhere($jefe));
        $this->assertSame(['Administrador', 'Vendedor'], array_column($this->rolesDe($jefe->id, $uno), 0));
    }

    public function test_restaurar_respaldo_viejo_con_rol_compartido_entre_empresas(): void
    {
        Role::query()->whereNotNull('team_id')->delete();
        $path = $this->respaldoViejo([
            'ana@test.co' => [$this->uno->id, 'Vendedor'],
            'beto@test.co' => [$this->dos->id, 'Vendedor'],
            'jefe@test.co' => [$this->uno->id, 'Administrador'],
        ]);
        $jefe = User::query()->where('email', 'jefe@test.co')->firstOrFail();

        app(BackupImporter::class)->import(Backup::query()->create(['kind' => 'restaurar', 'label' => 'x']), $path, $this->backupPassword, $jefe, bin2hex(random_bytes(16)));

        $copias = Role::query()->where('name', 'Vendedor')->whereNotNull('team_id')->pluck('team_id', 'id');
        $this->assertEqualsCanonicalizing([$this->uno->id, $this->dos->id], $copias->values()->map(fn ($t) => (int) $t)->all());
        $ana = (int) User::query()->where('email', 'ana@test.co')->value('id');
        $beto = (int) User::query()->where('email', 'beto@test.co')->value('id');
        $rolAna = DB::table('model_has_roles')->where('model_id', $ana)->value('role_id');
        $rolBeto = DB::table('model_has_roles')->where('model_id', $beto)->value('role_id');
        $this->assertNotEquals($rolAna, $rolBeto, 'cada empresa con su propia copia');
        $this->assertSame($this->uno->id, (int) $copias[$rolAna]);
        $this->assertSame($this->dos->id, (int) $copias[$rolBeto]);
        $this->assertTrue(Teams::isAdminEverywhere(User::query()->where('email', 'jefe@test.co')->firstOrFail()));
    }
}
