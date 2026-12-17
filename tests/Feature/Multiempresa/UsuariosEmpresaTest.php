<?php

namespace Tests\Feature\Multiempresa;

use App\Http\Controllers\Settings\UserController;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Role;
use App\Models\User;
use App\Support\CurrentCompany;
use App\Support\Multiempresa\CompanyTeamResolver;
use App\Support\Multiempresa\IdentityGuard;
use App\Support\Multiempresa\Teams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Configuración > Usuarios administra miembros de la empresa activa; los datos de la persona los protege IdentityGuard. */
class UsuariosEmpresaTest extends TestCase
{
    use RefreshDatabase;

    private Company $uno;

    private Company $dos;

    private string $originalPassword;

    private string $newPassword;

    private string $differentPassword;

    private string $apiToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalPassword = bin2hex(random_bytes(16));
        $this->newPassword = bin2hex(random_bytes(16));
        $this->differentPassword = bin2hex(random_bytes(16));
        $this->apiToken = bin2hex(random_bytes(32));
        CurrentCompany::set(null);
        DB::table('departments')->insertOrIgnore(['code' => '73', 'name' => 'Tolima']);
        DB::table('municipalities')->insertOrIgnore(['code' => '73001', 'department_code' => '73', 'name' => 'Ibagué']);
        $this->uno = Company::create(['nit' => '900000001', 'business_name' => 'Empresa Uno', 'municipality_code' => '73001', 'department_code' => '73']);
        $this->dos = Company::create(['nit' => '900000002', 'business_name' => 'Empresa Dos', 'municipality_code' => '73001', 'department_code' => '73']);
        Role::create(['name' => 'Administrador', 'guard_name' => 'web', 'team_id' => null]);
        Permission::create(['name' => 'configuracion.usuarios', 'guard_name' => 'web']);
        foreach ([$this->uno->id, $this->dos->id] as $id) {
            Role::create(['name' => 'Administrador', 'guard_name' => 'web', 'team_id' => $id]);
            Role::create(['name' => 'Vendedor', 'guard_name' => 'web', 'team_id' => $id]);
        }
    }

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        parent::tearDown();
    }

    /** Usuario con membresías (id => activa) y `users.company_id` = la primera. */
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

    private function rolesEn(User $user, int $companyId): array
    {
        return Teams::using($companyId, fn () => $user->fresh()->getRoleNames()->all());
    }

    private function adminDeUno(): User
    {
        $admin = $this->usuario([$this->uno->id => true], ['email' => 'admin@uno.test']);
        $this->rolEn($admin, $this->uno->id, 'Administrador');

        return $admin;
    }

    private function enUno(User $user): static
    {
        return $this->actingAs($user)->withSession([CurrentCompany::SESSION_KEY => $this->uno->id]);
    }

    public function test_agregar_correo_existente_crea_membresia_sin_tocar_contrasena(): void
    {
        $admin = $this->adminDeUno();
        $persona = $this->usuario([$this->dos->id => true], ['name' => 'Gerente', 'email' => 'gerente@test.co', 'password' => $this->originalPassword]);
        $hash = $persona->password;

        $this->enUno($admin)->post('/configuracion/usuarios', [
            'email' => 'GERENTE@test.co', 'name' => 'Otro Nombre', 'password' => $this->newPassword, 'roles' => ['Vendedor'],
            'is_seller' => true, 'siigo_id' => 'S-77', 'confirm_existing' => true,
        ])->assertRedirect('/configuracion/usuarios')->assertSessionHas('success');

        $persona->refresh();
        $this->assertSame(1, User::where('email', 'gerente@test.co')->count());
        $this->assertSame('Gerente', $persona->name);
        $this->assertSame($hash, $persona->password);
        $this->assertSame($this->dos->id, (int) $persona->company_id);
        $m = $persona->membershipIn($this->uno->id);
        $this->assertTrue((bool) $m->active);
        $this->assertTrue((bool) $m->is_seller);
        $this->assertSame('S-77', $m->siigo_id);
        $this->assertSame(['Vendedor'], $this->rolesEn($persona, $this->uno->id));
        $this->assertSame([], $this->rolesEn($persona, $this->dos->id));
    }

    public function test_agregar_cuenta_de_otra_empresa_sin_confirmar_se_rechaza(): void
    {
        $admin = $this->adminDeUno();
        $persona = $this->usuario([$this->dos->id => true], ['email' => 'gerente@test.co']);

        $this->enUno($admin)->post('/configuracion/usuarios', ['email' => 'gerente@test.co', 'roles' => ['Vendedor']])
            ->assertSessionHasErrors(['confirm_existing' => UserController::FOREIGN_ACCOUNT]);

        $this->assertNull($persona->membershipIn($this->uno->id));
        $this->assertSame([], $this->rolesEn($persona, $this->uno->id));

        $this->enUno($admin)->post('/configuracion/usuarios', ['email' => 'gerente@test.co', 'roles' => ['Vendedor'], 'confirm_existing' => true])
            ->assertRedirect('/configuracion/usuarios')->assertSessionHasNoErrors();
        $this->assertTrue((bool) $persona->membershipIn($this->uno->id)->active);
    }

    public function test_agregar_cuenta_que_comparte_empresa_con_el_admin_no_pide_confirmar(): void
    {
        $admin = $this->usuario([$this->uno->id => true, $this->dos->id => true]);
        $this->rolEn($admin, $this->uno->id, 'Administrador');
        $this->rolEn($admin, $this->dos->id, 'Administrador');
        $persona = $this->usuario([$this->dos->id => true], ['email' => 'aux@test.co']);

        $this->enUno($admin)->getJson('/configuracion/usuarios/buscar?email=aux@test.co')->assertJsonPath('warning', null);
        $this->enUno($admin)->post('/configuracion/usuarios', ['email' => 'aux@test.co', 'roles' => ['Vendedor']])
            ->assertRedirect('/configuracion/usuarios')->assertSessionHasNoErrors();

        $this->assertTrue((bool) $persona->membershipIn($this->uno->id)->active);
    }

    /** Usuario de Uno que administra usuarios sin ser Administrador. */
    private function jefeDeUno(): User
    {
        $jefe = $this->usuario([$this->uno->id => true]);
        Teams::using($this->uno->id, function () use ($jefe) {
            $rol = Role::create(['name' => 'Jefe', 'guard_name' => 'web', 'team_id' => $this->uno->id]);
            $rol->givePermissionTo('configuracion.usuarios');
            $jefe->assignRole($rol);
        });

        return $jefe;
    }

    public function test_unico_admin_no_se_quita_su_perfil(): void
    {
        $admin = $this->adminDeUno();

        $this->enUno($admin)->put("/configuracion/usuarios/{$admin->id}", [
            'name' => $admin->name, 'email' => $admin->email, 'roles' => ['Vendedor'], 'is_seller' => true,
        ])->assertSessionHasErrors(['roles' => UserController::LAST_ADMIN]);

        $this->assertSame(['Administrador'], $this->rolesEn($admin, $this->uno->id));
        $this->assertFalse((bool) $admin->membershipIn($this->uno->id)->is_seller);
    }

    public function test_no_se_quita_de_la_empresa_al_unico_admin(): void
    {
        $admin = $this->adminDeUno();

        $this->enUno($this->jefeDeUno())->delete("/configuracion/usuarios/{$admin->id}")
            ->assertSessionHasErrors(['user' => UserController::LAST_ADMIN]);

        $this->assertTrue((bool) $admin->membershipIn($this->uno->id)->active);
        $this->assertSame(['Administrador'], $this->rolesEn($admin, $this->uno->id));
    }

    public function test_no_se_desactiva_ni_se_degrada_al_unico_admin_desde_editar(): void
    {
        $admin = $this->adminDeUno();
        $jefe = $this->jefeDeUno();

        $this->enUno($jefe)->put("/configuracion/usuarios/{$admin->id}", [
            'name' => $admin->name, 'email' => $admin->email, 'roles' => ['Administrador'], 'active' => false,
        ])->assertSessionHasErrors(['roles' => UserController::LAST_ADMIN]);
        $this->enUno($jefe)->put("/configuracion/usuarios/{$admin->id}", [
            'name' => $admin->name, 'email' => $admin->email, 'roles' => ['Vendedor'], 'active' => true,
        ])->assertSessionHasErrors(['roles' => UserController::LAST_ADMIN]);

        $this->assertTrue((bool) $admin->membershipIn($this->uno->id)->active);
        $this->assertSame(['Administrador'], $this->rolesEn($admin, $this->uno->id));
    }

    public function test_con_dos_admins_si_se_quita_uno(): void
    {
        $admin = $this->adminDeUno();
        $otro = $this->usuario([$this->uno->id => true]);
        $this->rolEn($otro, $this->uno->id, 'Administrador');

        $this->enUno($admin)->delete("/configuracion/usuarios/{$otro->id}")->assertRedirect('/configuracion/usuarios')->assertSessionHasNoErrors();
        $this->assertFalse((bool) $otro->membershipIn($this->uno->id)->active);

        // Ahora es el único: tampoco puede quitarse el perfil.
        $this->enUno($admin)->put("/configuracion/usuarios/{$admin->id}", ['name' => $admin->name, 'email' => $admin->email, 'roles' => ['Vendedor']])
            ->assertSessionHasErrors(['roles' => UserController::LAST_ADMIN]);
    }

    public function test_admin_inactivo_no_cuenta_como_otro_admin(): void
    {
        $admin = $this->adminDeUno();
        $inactivo = $this->usuario([$this->uno->id => false]);
        $this->rolEn($inactivo, $this->uno->id, 'Administrador');

        $this->enUno($admin)->put("/configuracion/usuarios/{$admin->id}", ['name' => $admin->name, 'email' => $admin->email, 'roles' => ['Vendedor']])
            ->assertSessionHasErrors(['roles' => UserController::LAST_ADMIN]);
    }

    public function test_agregar_correo_nuevo_crea_usuario_y_membresia(): void
    {
        $admin = $this->adminDeUno();

        $this->enUno($admin)->post('/configuracion/usuarios', [
            'email' => 'nueva@test.co', 'name' => 'Nueva Persona', 'identification' => '123', 'password' => $this->newPassword,
            'roles' => ['Vendedor'], 'is_seller' => true,
        ])->assertRedirect('/configuracion/usuarios');

        $nueva = User::where('email', 'nueva@test.co')->firstOrFail();
        $this->assertSame('Nueva Persona', $nueva->name);
        $this->assertTrue(Hash::check($this->newPassword, $nueva->password));
        $this->assertSame([$this->uno->id], $nueva->activeCompanyIds());
        $this->assertTrue((bool) $nueva->membershipIn($this->uno->id)->is_seller);
        $this->assertSame(['Vendedor'], $this->rolesEn($nueva, $this->uno->id));
    }

    public function test_agregar_correo_nuevo_exige_nombre_y_contrasena(): void
    {
        $this->enUno($this->adminDeUno())->post('/configuracion/usuarios', ['email' => 'nueva@test.co', 'roles' => ['Vendedor']])
            ->assertSessionHasErrors(['name', 'password']);

        $this->assertFalse(User::where('email', 'nueva@test.co')->exists());
    }

    public function test_agregar_quien_ya_esta_activo_en_la_empresa_avisa(): void
    {
        $admin = $this->adminDeUno();
        $this->usuario([$this->uno->id => true], ['email' => 'ya@test.co']);

        $this->enUno($admin)->post('/configuracion/usuarios', ['email' => 'ya@test.co', 'roles' => ['Vendedor']])
            ->assertSessionHasErrors(['email' => 'Esta persona ya tiene acceso a esta empresa.']);
    }

    public function test_buscar_correo_dice_si_ya_existe(): void
    {
        $admin = $this->adminDeUno();
        // Solo está en Dos: no comparte empresa con este admin, así que no se revela su nombre completo.
        $this->usuario([$this->dos->id => true], ['name' => 'Gerente Ruiz', 'email' => 'gerente@test.co']);

        $this->enUno($admin)->getJson('/configuracion/usuarios/buscar?email=gerente@test.co')
            ->assertOk()->assertExactJson(['exists' => true, 'name' => 'G*** R***', 'member' => false, 'warning' => UserController::FOREIGN_ACCOUNT]);
        $this->enUno($admin)->getJson('/configuracion/usuarios/buscar?email=nadie@test.co')
            ->assertOk()->assertExactJson(['exists' => false, 'name' => null, 'member' => false, 'warning' => null]);
    }

    public function test_buscar_correo_da_el_nombre_si_comparte_empresa_activa_con_quien_busca(): void
    {
        $admin = $this->usuario([$this->uno->id => true, $this->dos->id => true]);
        $this->rolEn($admin, $this->uno->id, 'Administrador');
        $this->usuario([$this->dos->id => true], ['name' => 'Gerente Ruiz', 'email' => 'gerente@test.co']);
        $this->usuario([$this->dos->id => false], ['name' => 'Ex Empleado', 'email' => 'ex@test.co']);

        $this->enUno($admin)->getJson('/configuracion/usuarios/buscar?email=gerente@test.co')
            ->assertOk()->assertJsonPath('exists', true)->assertJsonPath('name', 'Gerente Ruiz');
        // Inactivo en la única empresa que comparten: ya no es compañero, solo se ve enmascarado.
        $this->enUno($admin)->getJson('/configuracion/usuarios/buscar?email=ex@test.co')
            ->assertOk()->assertJsonPath('exists', true)->assertJsonPath('name', 'E*** E***');
    }

    public function test_buscar_correo_tiene_limite_de_consultas(): void
    {
        $admin = $this->adminDeUno();

        for ($i = 0; $i < 30; $i++) {
            $this->enUno($admin)->getJson("/configuracion/usuarios/buscar?email=n{$i}@test.co")->assertOk();
        }
        $this->enUno($admin)->getJson('/configuracion/usuarios/buscar?email=otro@test.co')->assertStatus(429);
    }

    public function test_cuenta_absorbida_en_una_unificacion_no_se_puede_revivir(): void
    {
        $admin = $this->adminDeUno();
        $absorbida = $this->usuario([$this->dos->id => false],
            ['name' => 'Vieja', 'email' => 'fusionado+77@test.co', 'password' => $this->originalPassword, 'active' => false]);
        $usuarios = User::count();

        $this->enUno($admin)->getJson('/configuracion/usuarios/buscar?email=FUSIONADO%2B77@test.co')
            ->assertOk()->assertJsonPath('exists', false)->assertJsonPath('name', null);

        foreach (['fusionado+77@test.co', 'fusionado+999@test.co'] as $correo) {
            $this->enUno($admin)->post('/configuracion/usuarios', [
                'email' => $correo, 'name' => 'Nueva', 'password' => $this->newPassword, 'roles' => ['Vendedor'], 'confirm_existing' => true,
            ])->assertSessionHasErrors(['email' => UserController::ABSORBED_EMAIL]);
        }

        $this->assertSame($usuarios, User::count());
        $this->assertFalse((bool) $absorbida->fresh()->active);
        $this->assertNull($absorbida->membershipIn($this->uno->id));
    }

    public function test_quitar_acceso_desactiva_membresia_y_no_entra_a_esa_empresa(): void
    {
        $admin = $this->adminDeUno();
        $persona = $this->usuario([$this->uno->id => true, $this->dos->id => true]);
        $this->rolEn($persona, $this->uno->id, 'Vendedor');
        $this->rolEn($persona, $this->dos->id, 'Vendedor');

        $this->enUno($admin)->delete("/configuracion/usuarios/{$persona->id}")
            ->assertRedirect('/configuracion/usuarios')->assertSessionHas('success', 'Se quitó el acceso a esta empresa.');

        $persona->refresh();
        $this->assertTrue($persona->exists);
        $this->assertFalse((bool) $persona->membershipIn($this->uno->id)->active);
        $this->assertTrue((bool) $persona->active, 'sigue activo: le queda la otra empresa');
        $this->assertSame([], $this->rolesEn($persona, $this->uno->id));
        $this->assertSame(['Vendedor'], $this->rolesEn($persona, $this->dos->id));
        $this->assertSame($this->dos->id, CurrentCompany::resolveFor($persona));

        $this->actingAs($persona)->withSession([CurrentCompany::SESSION_KEY => $this->dos->id])
            ->post('/empresa-activa', ['company_id' => $this->uno->id])->assertForbidden();
    }

    public function test_quitar_la_ultima_empresa_desactiva_al_usuario(): void
    {
        $admin = $this->adminDeUno();
        $persona = $this->usuario([$this->uno->id => true]);

        $this->enUno($admin)->delete("/configuracion/usuarios/{$persona->id}")->assertRedirect('/configuracion/usuarios');

        $this->assertFalse((bool) $persona->fresh()->active);
        $this->assertNull(CurrentCompany::resolveFor($persona->fresh()));
    }

    public function test_no_se_quita_a_si_mismo(): void
    {
        $admin = $this->adminDeUno();

        $this->enUno($admin)->delete("/configuracion/usuarios/{$admin->id}")
            ->assertSessionHasErrors(['user' => 'No puedes quitarte a ti mismo de la empresa.']);

        $this->assertTrue((bool) $admin->membershipIn($this->uno->id)->active);
    }

    public function test_admin_de_una_sola_empresa_no_cambia_correo_ni_contrasena(): void
    {
        $admin = $this->adminDeUno();
        $gerente = $this->usuario([$this->uno->id => true, $this->dos->id => true],
            ['name' => 'Gerente', 'email' => 'gerente@test.co', 'identification' => '111', 'password' => $this->originalPassword]);
        $this->rolEn($gerente, $this->uno->id, 'Vendedor');
        $this->rolEn($gerente, $this->dos->id, 'Administrador');
        $hash = $gerente->password;

        $this->assertFalse(IdentityGuard::canEditIdentity($admin, $gerente));

        foreach ([['email' => 'mio@test.co'], ['password' => $this->differentPassword], ['name' => 'Otro'], ['identification' => '999']] as $cambio) {
            $this->enUno($admin)->put("/configuracion/usuarios/{$gerente->id}", [
                'name' => 'Gerente', 'email' => 'gerente@test.co', 'identification' => '111', 'roles' => ['Administrador'], 'is_seller' => true, ...$cambio,
            ])->assertSessionHasErrors([array_key_first($cambio) => IdentityGuard::MESSAGE]);
        }

        $gerente->refresh();
        $this->assertSame('gerente@test.co', $gerente->email);
        $this->assertSame('Gerente', $gerente->name);
        $this->assertSame('111', $gerente->identification);
        $this->assertSame($hash, $gerente->password);
        // Nada cambia: ni rol ni vendedor de esta empresa.
        $this->assertSame(['Vendedor'], $this->rolesEn($gerente, $this->uno->id));
        $this->assertFalse((bool) $gerente->membershipIn($this->uno->id)->is_seller);
    }

    public function test_admin_de_una_sola_empresa_si_cambia_rol_y_vendedor(): void
    {
        $admin = $this->adminDeUno();
        $gerente = $this->usuario([$this->uno->id => true, $this->dos->id => true], ['name' => 'Gerente', 'email' => 'gerente@test.co']);
        $this->rolEn($gerente, $this->uno->id, 'Vendedor');
        $this->rolEn($gerente, $this->dos->id, 'Administrador');

        $this->enUno($admin)->put("/configuracion/usuarios/{$gerente->id}", [
            'name' => 'Gerente', 'email' => 'gerente@test.co', 'roles' => ['Administrador'], 'is_seller' => true, 'siigo_id' => 'X1', 'active' => true,
        ])->assertRedirect('/configuracion/usuarios')->assertSessionHasNoErrors();

        $this->assertSame(['Administrador'], $this->rolesEn($gerente, $this->uno->id));
        $this->assertSame(['Administrador'], $this->rolesEn($gerente, $this->dos->id));
        $m = $gerente->membershipIn($this->uno->id);
        $this->assertTrue((bool) $m->is_seller);
        $this->assertSame('X1', $m->siigo_id);
        $this->assertFalse((bool) $gerente->membershipIn($this->dos->id)->is_seller);
    }

    public function test_edicion_muestra_datos_de_solo_lectura_si_trabaja_en_otras_empresas(): void
    {
        $admin = $this->adminDeUno();
        $gerente = $this->usuario([$this->uno->id => true, $this->dos->id => true]);

        $this->enUno($admin)->get("/configuracion/usuarios/{$gerente->id}/editar")->assertOk()
            ->assertInertia(fn ($p) => $p->where('user.can_edit_identity', false)
                ->where('identityMessage', 'Esta persona también trabaja en otras empresas; sus datos los cambia ella desde Mi perfil.'));
    }

    public function test_admin_de_todas_sus_empresas_si_puede(): void
    {
        $admin = $this->usuario([$this->uno->id => true, $this->dos->id => true], ['email' => 'admin@uno.test']);
        $this->rolEn($admin, $this->uno->id, 'Administrador');
        $this->rolEn($admin, $this->dos->id, 'Administrador');
        $persona = $this->usuario([$this->uno->id => true, $this->dos->id => true], ['name' => 'Auxiliar', 'email' => 'aux@test.co']);
        $this->rolEn($persona, $this->uno->id, 'Vendedor');

        $this->assertTrue(IdentityGuard::canEditIdentity($admin, $persona));

        $this->enUno($admin)->put("/configuracion/usuarios/{$persona->id}", [
            'name' => 'Auxiliar Contable', 'email' => 'auxiliar@test.co', 'identification' => '555', 'password' => $this->newPassword,
            'roles' => ['Vendedor'], 'active' => true,
        ])->assertRedirect('/configuracion/usuarios')->assertSessionHasNoErrors();

        $persona->refresh();
        $this->assertSame('Auxiliar Contable', $persona->name);
        $this->assertSame('auxiliar@test.co', $persona->email);
        $this->assertSame('555', $persona->identification);
        $this->assertTrue(Hash::check($this->newPassword, $persona->password));
    }

    public function test_permiso_de_usuarios_en_todas_sus_empresas_tambien_cuenta(): void
    {
        $jefe = $this->usuario([$this->uno->id => true, $this->dos->id => true]);
        foreach ([$this->uno->id, $this->dos->id] as $id) {
            Teams::using($id, function () use ($jefe, $id) {
                $rol = Role::create(['name' => 'Jefe', 'guard_name' => 'web', 'team_id' => $id]);
                $rol->givePermissionTo('configuracion.usuarios');
                $jefe->assignRole($rol);
            });
        }
        $persona = $this->usuario([$this->uno->id => true, $this->dos->id => true]);
        $soloUno = $this->usuario([$this->uno->id => true]);
        $tambienInactivaEnDos = $this->usuario([$this->uno->id => true, $this->dos->id => false]);

        $this->assertTrue(IdentityGuard::canEditIdentity($jefe, $persona));
        $this->assertTrue(IdentityGuard::canEditIdentity($jefe, $soloUno));
        $this->assertTrue(IdentityGuard::canEditIdentity($jefe, $tambienInactivaEnDos));
        $this->assertTrue(IdentityGuard::canEditIdentity($persona, $persona));
        $this->assertFalse(IdentityGuard::canEditIdentity($persona, $soloUno));
    }

    public function test_admin_sin_membresia_activa_en_otra_empresa_no_cuenta_alla(): void
    {
        // Tiene el rol en Dos pero su membresía en Dos está inactiva: no es administrador allá.
        $admin = $this->usuario([$this->uno->id => true, $this->dos->id => false]);
        $this->rolEn($admin, $this->uno->id, 'Administrador');
        $this->rolEn($admin, $this->dos->id, 'Administrador');
        $persona = $this->usuario([$this->uno->id => true, $this->dos->id => true]);

        $this->assertFalse(IdentityGuard::canEditIdentity($admin, $persona));
    }

    public function test_membresia_inactiva_en_otra_empresa_tambien_protege_sus_datos(): void
    {
        // Dos la desactivó; si Uno le cambiara la clave, al reactivarla en Dos ese admin conocería su clave de Dos.
        $admin = $this->adminDeUno();
        $persona = $this->usuario([$this->uno->id => true, $this->dos->id => false],
            ['name' => 'Persona', 'email' => 'persona@test.co', 'password' => $this->originalPassword]);
        $this->rolEn($persona, $this->uno->id, 'Vendedor');
        $hash = $persona->password;

        $this->assertFalse(IdentityGuard::canEditIdentity($admin, $persona));

        foreach ([['password' => $this->differentPassword], ['email' => 'tomado@test.co']] as $cambio) {
            $this->enUno($admin)->put("/configuracion/usuarios/{$persona->id}", [
                'name' => 'Persona', 'email' => 'persona@test.co', 'roles' => ['Vendedor'], 'active' => true, ...$cambio,
            ])->assertSessionHasErrors([array_key_first($cambio) => IdentityGuard::MESSAGE]);
        }

        $persona->refresh();
        $this->assertSame('persona@test.co', $persona->email);
        $this->assertSame($hash, $persona->password);
    }

    public function test_membresia_inactiva_solo_permite_reactivarla(): void
    {
        $admin = $this->adminDeUno();
        // Inactiva aquí, activa en Dos (donde este admin no manda).
        $persona = $this->usuario([$this->uno->id => false, $this->dos->id => true], ['name' => 'Ex', 'email' => 'ex@test.co', 'password' => $this->originalPassword]);
        $hash = $persona->password;

        // Sin reactivar no se cambia nada, ni siquiera lo de esta empresa.
        $this->enUno($admin)->put("/configuracion/usuarios/{$persona->id}", [
            'name' => 'Ex', 'email' => 'ex@test.co', 'roles' => ['Vendedor'], 'is_seller' => true, 'active' => false,
        ])->assertSessionHasErrors(['active' => 'Esta persona no tiene acceso a esta empresa. Actívala para poder editarla.']);
        $this->assertFalse((bool) $persona->membershipIn($this->uno->id)->is_seller);
        $this->assertSame([], $this->rolesEn($persona, $this->uno->id));

        // Reactivar con datos de identidad distintos: se rechaza todo.
        $this->enUno($admin)->put("/configuracion/usuarios/{$persona->id}", [
            'name' => 'Ex', 'email' => 'mio@test.co', 'password' => $this->differentPassword, 'roles' => ['Vendedor'], 'active' => true,
        ])->assertSessionHasErrors(['email' => UserController::REACTIVATE_FIRST, 'password' => UserController::REACTIVATE_FIRST]);
        $this->assertFalse((bool) $persona->membershipIn($this->uno->id)->active);
        $this->assertSame($hash, $persona->fresh()->password);

        // Reactivar sin tocar la identidad sí.
        $this->enUno($admin)->put("/configuracion/usuarios/{$persona->id}", [
            'name' => 'Ex', 'email' => 'ex@test.co', 'roles' => ['Vendedor'], 'active' => true,
        ])->assertRedirect('/configuracion/usuarios')->assertSessionHasNoErrors();
        $this->assertTrue((bool) $persona->membershipIn($this->uno->id)->active);
        $this->assertSame(['Vendedor'], $this->rolesEn($persona, $this->uno->id));
    }

    public function test_membresia_inactiva_no_permite_cambiar_identidad_aunque_sea_su_unica_empresa(): void
    {
        $admin = $this->adminDeUno();
        $persona = $this->usuario([$this->uno->id => false], ['email' => 'ex@test.co']);

        $this->enUno($admin)->put("/configuracion/usuarios/{$persona->id}", [
            'name' => 'Ex', 'email' => 'mio@test.co', 'roles' => ['Vendedor'], 'active' => true,
        ])->assertSessionHasErrors(['email' => UserController::REACTIVATE_FIRST]);

        $this->assertSame('ex@test.co', $persona->fresh()->email);
    }

    public function test_sus_propios_datos_se_cambian_en_mi_perfil(): void
    {
        $admin = $this->adminDeUno();

        $this->enUno($admin)->put("/configuracion/usuarios/{$admin->id}", [
            'name' => $admin->name, 'email' => 'otro@test.co', 'roles' => ['Administrador'], 'active' => true,
        ])->assertSessionHasErrors(['email' => 'Tus datos los cambias desde Mi perfil.']);

        $this->assertSame('admin@uno.test', $admin->fresh()->email);
    }

    public function test_usuario_de_otra_empresa_no_se_ve(): void
    {
        $admin = $this->adminDeUno();
        $ajeno = $this->usuario([$this->dos->id => true]);

        $this->enUno($admin)->get("/configuracion/usuarios/{$ajeno->id}/editar")->assertNotFound();
        $this->enUno($admin)->put("/configuracion/usuarios/{$ajeno->id}", ['name' => 'x', 'email' => 'x@test.co', 'roles' => ['Vendedor']])->assertNotFound();
        $this->enUno($admin)->delete("/configuracion/usuarios/{$ajeno->id}")->assertNotFound();
    }

    public function test_api_rechaza_llave_de_usuario_sin_membresia_activa(): void
    {
        $dueno = $this->usuario([$this->uno->id => false, $this->dos->id => true]);
        $this->llaveApi($this->uno->id, $dueno->id, $this->apiToken);

        $this->withHeader('Authorization', 'Bearer '.$this->apiToken)->getJson('/api/v1/usuarios')
            ->assertForbidden()->assertExactJson(['message' => 'El usuario de esta llave ya no tiene acceso a la empresa.']);
    }

    public function test_api_fija_el_equipo_de_permisos_de_la_empresa_de_la_llave(): void
    {
        $dueno = $this->usuario([$this->uno->id => true]);
        $this->rolEn($dueno, $this->uno->id, 'Administrador');
        $this->llaveApi($this->uno->id, $dueno->id, $this->apiToken);
        // Un equipo de otra empresa quedó fijado (p. ej. por un proceso anterior en el mismo worker).
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->dos->id);

        $this->withHeader('Authorization', 'Bearer '.$this->apiToken)->getJson('/api/v1/usuarios')->assertOk();

        $this->assertSame($this->uno->id, (int) app(CompanyTeamResolver::class)->explicitTeamId());
    }

    private function llaveApi(int $companyId, int $userId, string $token): void
    {
        DB::table('app_settings')->insert(['company_id' => $companyId, 'key' => 'api',
            'value' => json_encode(['enabled' => true, 'scopes' => 'Lectura', 'allowed_ips' => '']), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('api_tokens')->insert(['company_id' => $companyId, 'user_id' => $userId, 'name' => 'prueba',
            'token' => hash('sha256', $token), 'created_at' => now(), 'updated_at' => now()]);
    }
}
