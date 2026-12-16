<?php

namespace Tests\Feature\Multiempresa;

use App\Models\Company;
use App\Models\User;
use App\Support\CurrentCompany;
use App\Support\Multiempresa\Teams;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * La migración de multiempresa parte de datos reales «antes» (sin team_id ni company_user):
 * se deshace la última migración, se siembra el estado viejo con SQL y se vuelve a migrar.
 *
 * No usa RefreshDatabase: el DDL de MySQL confirma la transacción de la prueba. Cada prueba
 * corre migrate:fresh y al terminar marca la base como sucia para que la siguiente prueba
 * con RefreshDatabase vuelva a migrar desde cero.
 */
class MigracionMembresiasTest extends TestCase
{
    private User $a;

    private User $b;

    private int $empresa1;

    private int $empresa2;

    private int $rolesAntes;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::set(null);

        $this->artisan('migrate:fresh');
        $this->artisan('migrate:rollback', ['--step' => 1]);

        $this->empresa1 = Company::create(['nit' => '900000001', 'business_name' => 'Empresa Uno', 'municipality_code' => '73001', 'department_code' => '73'])->id;
        $this->empresa2 = Company::create(['nit' => '900000002', 'business_name' => 'Empresa Dos', 'municipality_code' => '73001', 'department_code' => '73'])->id;

        $now = now();
        $permiso = DB::table('permissions')->insertGetId(['name' => 'contabilidad.ver', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $auxiliar = DB::table('roles')->insertGetId(['name' => 'Auxiliar contable', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $admin = DB::table('roles')->insertGetId(['name' => 'Administrador', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('roles')->insert(['name' => 'Sin uso', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $compartido = DB::table('roles')->insertGetId(['name' => 'Vendedor', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $ventas = DB::table('permissions')->insertGetId(['name' => 'ventas.ver', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $directo = DB::table('permissions')->insertGetId(['name' => 'reportes.ver', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('role_has_permissions')->insert([
            ['role_id' => $auxiliar, 'permission_id' => $permiso],
            ['role_id' => $compartido, 'permission_id' => $ventas],
        ]);

        $this->a = User::factory()->create(['company_id' => $this->empresa1, 'is_seller' => true, 'siigo_id' => '77']);
        $this->b = User::factory()->create(['company_id' => $this->empresa2]);
        DB::table('model_has_roles')->insert([
            ['role_id' => $auxiliar, 'model_type' => User::class, 'model_id' => $this->a->id],
            ['role_id' => $admin, 'model_type' => User::class, 'model_id' => $this->b->id],
            ['role_id' => $compartido, 'model_type' => User::class, 'model_id' => $this->a->id],
            ['role_id' => $compartido, 'model_type' => User::class, 'model_id' => $this->b->id],
        ]);
        DB::table('model_has_permissions')->insert(['permission_id' => $directo, 'model_type' => User::class, 'model_id' => $this->a->id]);

        $this->rolesAntes = DB::table('roles')->count();
        $this->artisan('migrate');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    public function test_cada_usuario_queda_con_membresia_en_su_empresa(): void
    {
        $this->assertSame(2, DB::table('company_user')->count());

        $a = $this->a->membershipIn($this->empresa1);
        $this->assertNotNull($a);
        $this->assertTrue($a->is_seller);
        $this->assertSame('77', $a->siigo_id);
        $this->assertTrue($a->active);
        $this->assertNull($this->a->membershipIn($this->empresa2));

        $this->assertNotNull($this->b->membershipIn($this->empresa2));
        $this->assertFalse($this->b->membershipIn($this->empresa2)->is_seller);
        $this->assertNull($this->b->membershipIn($this->empresa1));

        $this->assertSame([$this->empresa1], $this->a->activeCompanyIds());
        $this->assertTrue($this->a->belongsToCompany($this->empresa1));
        $this->assertFalse($this->a->belongsToCompany($this->empresa2));
        $this->assertSame([$this->empresa1], $this->a->companies->pluck('id')->all());
    }

    public function test_roles_se_copian_por_empresa_con_sus_permisos(): void
    {
        $copia = DB::table('roles')->where(['name' => 'Auxiliar contable', 'team_id' => $this->empresa1])->first();
        $this->assertNotNull($copia);
        // La copia recuerda su plantilla, para seguir siéndolo aunque la empresa la renombre.
        $this->assertSame(
            (int) DB::table('roles')->where('name', 'Auxiliar contable')->whereNull('team_id')->value('id'),
            (int) $copia->template_id
        );
        $this->assertTrue(DB::table('role_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('role_has_permissions.role_id', $copia->id)
            ->where('permissions.name', 'contabilidad.ver')
            ->exists());

        // La asignación apunta a la copia de la empresa, en el equipo de esa empresa.
        $this->assertSame(1, DB::table('model_has_roles')
            ->where(['model_id' => $this->a->id, 'role_id' => $copia->id, 'team_id' => $this->empresa1])->count());

        // Los roles sin uso quedan como plantilla.
        $this->assertTrue(DB::table('roles')->where('name', 'Sin uso')->whereNull('team_id')->exists());
        $this->assertFalse(DB::table('roles')->where('name', 'Sin uso')->whereNotNull('team_id')->exists());

        $this->assertTrue(Teams::using($this->empresa1, fn () => $this->a->fresh()->hasRole('Auxiliar contable')));
        $this->assertFalse(Teams::using($this->empresa2, fn () => $this->a->fresh()->hasRole('Auxiliar contable')));
        $this->assertTrue(Teams::using($this->empresa1, fn () => $this->a->fresh()->hasPermissionTo('contabilidad.ver')));
        $this->assertFalse(Teams::using($this->empresa2, fn () => $this->a->fresh()->hasPermissionTo('contabilidad.ver')));
    }

    public function test_admin_de_una_empresa_no_es_admin_en_otra(): void
    {
        $this->assertTrue(Teams::using($this->empresa2, fn () => $this->b->fresh()->hasRole('Administrador')));
        $this->assertFalse(Teams::using($this->empresa1, fn () => $this->b->fresh()->hasRole('Administrador')));
    }

    public function test_asignar_por_nombre_dentro_de_una_empresa_usa_la_copia_de_esa_empresa(): void
    {
        $copia = DB::table('roles')->where(['name' => 'Auxiliar contable', 'team_id' => $this->empresa1])->value('id');
        $c = User::factory()->create(['company_id' => $this->empresa1]);

        Teams::using($this->empresa1, fn () => $c->assignRole('Auxiliar contable'));

        $this->assertSame([$copia], DB::table('model_has_roles')->where('model_id', $c->id)->pluck('role_id')->all());
        $this->assertSame($this->empresa1, (int) DB::table('model_has_roles')->where('model_id', $c->id)->value('team_id'));
    }

    public function test_teams_using_restaura_el_equipo_y_limpia_roles_del_usuario_autenticado(): void
    {
        $this->actingAs($this->b);
        $this->assertTrue($this->b->hasRole('Administrador')); // equipo = empresa del usuario autenticado

        $this->assertFalse(Teams::using($this->empresa1, fn () => $this->b->hasRole('Administrador')));
        $this->assertSame($this->empresa2, getPermissionsTeamId());
        $this->assertTrue($this->b->hasRole('Administrador'));
    }

    public function test_rollback_deja_los_roles_globales(): void
    {
        $this->artisan('migrate:rollback', ['--step' => 1]);

        $this->assertFalse(Schema::hasTable('company_user'));
        $this->assertFalse(Schema::hasColumn('roles', 'team_id'));
        $this->assertFalse(Schema::hasColumn('model_has_roles', 'team_id'));
        $this->assertSame($this->rolesAntes, DB::table('roles')->count());
        $templates = DB::table('roles')->whereIn('name', ['Auxiliar contable', 'Vendedor'])->orderBy('id')->pluck('id')->all();
        $this->assertSame($templates, DB::table('model_has_roles')->where('model_id', $this->a->id)->orderBy('role_id')->pluck('role_id')->all());
        $this->assertSame(1, DB::table('model_has_permissions')->where('model_id', $this->a->id)->count());
    }

    public function test_rol_compartido_se_copia_a_cada_empresa_con_sus_permisos(): void
    {
        foreach ([[$this->a, $this->empresa1], [$this->b, $this->empresa2]] as [$user, $empresa]) {
            $copia = DB::table('roles')->where(['name' => 'Vendedor', 'team_id' => $empresa])->value('id');
            $this->assertNotNull($copia);
            $this->assertSame(1, DB::table('model_has_roles')->where(['model_id' => $user->id, 'role_id' => $copia, 'team_id' => $empresa])->count());
            $this->assertTrue(Teams::using($empresa, fn () => $user->fresh()->hasPermissionTo('ventas.ver')));
        }
        $this->assertTrue(DB::table('roles')->where('name', 'Vendedor')->whereNull('team_id')->exists());
    }

    public function test_permiso_directo_queda_en_la_empresa_del_usuario(): void
    {
        $this->assertSame($this->empresa1, (int) DB::table('model_has_permissions')->where('model_id', $this->a->id)->value('team_id'));
        $this->assertTrue(Teams::using($this->empresa1, fn () => $this->a->fresh()->hasDirectPermission('reportes.ver')));
        $this->assertFalse(Teams::using($this->empresa2, fn () => $this->a->fresh()->hasDirectPermission('reportes.ver')));
    }

    public function test_scope_role_sin_equipo_encuentra_a_quien_tiene_la_copia(): void
    {
        $this->assertNull(getPermissionsTeamId());

        $this->assertSame([$this->b->id], User::role('Administrador')->pluck('id')->all());
        $this->assertSame([$this->a->id, $this->b->id], User::role('Vendedor')->orderBy('id')->pluck('id')->all());
        $this->assertSame([$this->a->id], User::withoutRole('Administrador')->pluck('id')->all());
    }

    public function test_scope_role_con_equipo_solo_ve_esa_empresa(): void
    {
        $this->assertSame([], Teams::using($this->empresa1, fn () => User::role('Administrador')->pluck('id')->all()));
        $this->assertSame([$this->b->id], Teams::using($this->empresa2, fn () => User::role('Administrador')->pluck('id')->all()));
        $this->assertSame([$this->a->id], Teams::using($this->empresa1, fn () => User::role('Vendedor')->pluck('id')->all()));
        $this->assertSame([$this->b->id], Teams::using($this->empresa2, fn () => User::role('Vendedor')->pluck('id')->all()));
    }
}
