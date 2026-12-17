<?php

namespace Tests\Feature\Multiempresa;

use App\Models\Company;
use App\Models\User;
use App\Support\CurrentCompany;
use App\Support\Multiempresa\Teams;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * La migración de multiempresa se puede volver a correr después de fallar a mitad de camino: MySQL confirma cada
 * cambio de estructura al momento y el contenedor reintenta `migrate --force`. Cada escenario deja la base como
 * quedaría tras un fallo en un punto distinto, vuelve a migrar y compara estructura y datos con una corrida limpia.
 *
 * Como MigracionMembresiasTest, no usa RefreshDatabase y deja la base marcada como sucia al terminar.
 */
class MigracionReintentoTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_12_15_000001_create_company_user_and_permission_teams.php';

    private const TABLES = ['company_user', 'roles', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'];

    private static ?array $clean = null;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::set(null);
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    public static function escenarios(): array
    {
        return [
            'dos veces seguidas' => ['dos_veces'],
            'solo la tabla de membresías' => ['tabla_creada'],
            'tabla de membresías sin llaves' => ['tabla_sin_llaves'],
            'roles a medias' => ['roles_a_medias'],
            'pivote sin llave primaria' => ['pivote_sin_llave_primaria'],
            'datos a medias' => ['datos_a_medias'],
        ];
    }

    #[DataProvider('escenarios')]
    public function test_la_migracion_se_puede_reintentar_y_queda_igual_que_una_corrida_limpia(string $escenario): void
    {
        $clean = self::$clean ??= $this->cleanRun();

        $this->legacyState();
        $this->{'partial_'.$escenario}();
        $this->artisan('migrate')->assertSuccessful();
        if ($escenario === 'dos_veces') {
            (require base_path(self::MIGRATION))->up();
        }

        $this->assertSame($clean, $this->snapshot());
    }

    private function cleanRun(): array
    {
        $this->legacyState();
        $this->artisan('migrate')->assertSuccessful();

        return $this->snapshot();
    }

    /** Base de antes de multiempresa con datos reales: dos empresas, roles en uso, sin uso y compartidos. */
    private function legacyState(): void
    {
        $this->artisan('migrate:fresh');
        $this->artisan('migrate:rollback', ['--step' => 1]);

        $e1 = Company::create(['nit' => '900000001', 'business_name' => 'Empresa Uno', 'municipality_code' => '73001', 'department_code' => '73'])->id;
        $e2 = Company::create(['nit' => '900000002', 'business_name' => 'Empresa Dos', 'municipality_code' => '73001', 'department_code' => '73'])->id;

        $now = now();
        $permiso = DB::table('permissions')->insertGetId(['name' => 'contabilidad.ver', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $ventas = DB::table('permissions')->insertGetId(['name' => 'ventas.ver', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $directo = DB::table('permissions')->insertGetId(['name' => 'reportes.ver', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $auxiliar = DB::table('roles')->insertGetId(['name' => 'Auxiliar contable', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $admin = DB::table('roles')->insertGetId(['name' => 'Administrador', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('roles')->insert(['name' => 'Sin uso', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $vendedor = DB::table('roles')->insertGetId(['name' => 'Vendedor', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('role_has_permissions')->insert([
            ['role_id' => $auxiliar, 'permission_id' => $permiso],
            ['role_id' => $vendedor, 'permission_id' => $ventas],
        ]);

        $a = User::factory()->create(['company_id' => $e1, 'is_seller' => true, 'siigo_id' => '77']);
        $b = User::factory()->create(['company_id' => $e2, 'active' => false]);
        DB::table('model_has_roles')->insert([
            ['role_id' => $auxiliar, 'model_type' => User::class, 'model_id' => $a->id],
            ['role_id' => $admin, 'model_type' => User::class, 'model_id' => $b->id],
            ['role_id' => $vendedor, 'model_type' => User::class, 'model_id' => $a->id],
            ['role_id' => $vendedor, 'model_type' => User::class, 'model_id' => $b->id],
        ]);
        DB::table('model_has_permissions')->insert(['permission_id' => $directo, 'model_type' => User::class, 'model_id' => $a->id]);
    }

    private function partial_dos_veces(): void {}

    private function partial_tabla_creada(): void
    {
        $this->createCompanyUser(withKeys: true);
    }

    private function partial_tabla_sin_llaves(): void
    {
        $this->createCompanyUser(withKeys: false);
    }

    /** Falló entre quitar la única vieja de roles y crear la nueva. */
    private function partial_roles_a_medias(): void
    {
        $this->createCompanyUser(withKeys: true);
        Schema::table('roles', function (Blueprint $t) {
            $t->unsignedBigInteger('team_id')->nullable()->after('id');
            $t->index('team_id', 'roles_team_foreign_key_index');
            $t->dropUnique('roles_name_guard_name_unique');
        });
    }

    /** Falló en model_has_roles después de quitar la llave foránea y la primaria. */
    private function partial_pivote_sin_llave_primaria(): void
    {
        $this->createCompanyUser(withKeys: true);
        Schema::table('roles', function (Blueprint $t) {
            $t->unsignedBigInteger('team_id')->nullable()->after('id');
            $t->index('team_id', 'roles_team_foreign_key_index');
            $t->dropUnique('roles_name_guard_name_unique');
            $t->unique(['team_id', 'name', 'guard_name']);
            $t->unsignedBigInteger(Teams::TEMPLATE)->nullable()->after('team_id');
        });
        Schema::table('model_has_permissions', function (Blueprint $t) {
            $t->unsignedBigInteger('team_id')->default(0);
            $t->index('team_id', 'model_has_permissions_team_foreign_key_index');
            $t->dropForeign(['permission_id']);
            $t->dropPrimary();
            $t->primary(['team_id', 'permission_id', 'model_id', 'model_type'], 'model_has_permissions_permission_model_type_primary');
            $t->foreign('permission_id')->references('id')->on('permissions')->cascadeOnDelete();
        });
        Schema::table('model_has_roles', function (Blueprint $t) {
            $t->unsignedBigInteger('team_id')->default(0);
            $t->index('team_id', 'model_has_roles_team_foreign_key_index');
            $t->dropForeign(['role_id']);
            $t->dropPrimary();
        });
    }

    /** Toda la estructura lista; falló pasando los datos: una copia de rol y una membresía ya existen. */
    private function partial_datos_a_medias(): void
    {
        $this->partial_pivote_sin_llave_primaria();
        Schema::table('model_has_roles', function (Blueprint $t) {
            $t->primary(['team_id', 'role_id', 'model_id', 'model_type'], 'model_has_roles_role_model_type_primary');
            $t->foreign('role_id')->references('id')->on('roles')->cascadeOnDelete();
        });
        Schema::table('roles', fn (Blueprint $t) => $t->foreign(Teams::TEMPLATE)->references('id')->on('roles')->nullOnDelete());

        $a = User::query()->orderBy('id')->first();
        Teams::copyRole((int) DB::table('roles')->where('name', 'Vendedor')->value('id'), (int) $a->company_id);
        DB::table('company_user')->insert([
            'company_id' => $a->company_id, 'user_id' => $a->id, 'active' => true, 'is_seller' => true, 'siigo_id' => '77',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function createCompanyUser(bool $withKeys): void
    {
        Schema::create('company_user', function (Blueprint $table) use ($withKeys) {
            $table->id();
            $withKeys ? $table->foreignId('company_id')->constrained()->cascadeOnDelete() : $table->unsignedBigInteger('company_id');
            $withKeys ? $table->foreignId('user_id')->constrained()->cascadeOnDelete() : $table->unsignedBigInteger('user_id');
            $table->boolean('active')->default(true);
            $table->boolean('is_seller')->default(false);
            $table->string('siigo_id')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            if ($withKeys) {
                $table->unique(['company_id', 'user_id']);
            }
        });
    }

    /** Estructura y datos sin ids generados (una copia hecha antes del fallo puede tener otro id). */
    private function snapshot(): array
    {
        $schema = [];
        foreach (self::TABLES as $table) {
            $indexes = Schema::getIndexes($table);
            $fks = array_map(fn ($fk) => [$fk['name'], $fk['columns'], $fk['foreign_table'], $fk['on_delete']], Schema::getForeignKeys($table));
            usort($indexes, fn ($x, $y) => strcmp($x['name'], $y['name']));
            sort($fks);
            $schema[$table] = [
                'columns' => array_map(fn ($c) => [$c['name'], $c['type'], $c['nullable'], $c['default']], Schema::getColumns($table)),
                'indexes' => $indexes,
                'foreign' => $fks,
            ];
        }

        $role = fn ($id) => ($r = DB::table('roles')->find($id)) ? $r->name.'@'.($r->team_id ?? '-') : null;
        $rows = fn (string $table, callable $map) => collect(DB::table($table)->get())->map($map)->sort()->values()->all();

        return [
            'schema' => $schema,
            'roles' => $rows('roles', fn ($r) => [$r->name, $r->guard_name, $r->team_id, $role($r->template_id)]),
            'role_has_permissions' => $rows('role_has_permissions', fn ($r) => [$role($r->role_id), DB::table('permissions')->where('id', $r->permission_id)->value('name')]),
            'model_has_roles' => $rows('model_has_roles', fn ($r) => [$role($r->role_id), $r->model_type, $r->model_id, $r->team_id]),
            'model_has_permissions' => $rows('model_has_permissions', fn ($r) => [$r->permission_id, $r->model_type, $r->model_id, $r->team_id]),
            'company_user' => $rows('company_user', fn ($r) => [$r->company_id, $r->user_id, (bool) $r->active, (bool) $r->is_seller, $r->siigo_id]),
        ];
    }
}
