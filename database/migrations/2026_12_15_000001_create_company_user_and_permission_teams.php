<?php

use App\Support\Multiempresa\LegacyMembershipUpgrade;
use App\Support\Multiempresa\Teams;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Multiempresa: membresías por empresa (company_user) y roles por empresa (equipos de spatie, team_id = empresa).
 *
 * - Agrega team_id a roles, model_has_roles y model_has_permissions como lo hace permission:setup-teams
 *   (en una base nueva ya vienen porque create_permission_tables lee teams => true).
 * - Cada rol en uso se copia a cada empresa que lo usa, con sus permisos, y las asignaciones pasan a la copia
 *   con team_id = users.company_id. El rol original queda con team_id null como plantilla (igual los roles sin uso).
 * - Cada copia guarda en roles.template_id la plantilla de la que salió (Teams::copyRole).
 * - Cada usuario con empresa queda con su membresía en esa empresa (active, is_seller, siigo_id de users).
 * Los pasos de datos están en LegacyMembershipUpgrade, que también usa la restauración de respaldos viejos.
 */
return new class extends Migration
{
    private const TEAM = 'team_id';

    /**
     * Se puede volver a correr después de fallar en cualquier punto: MySQL confirma cada cambio de estructura al
     * momento, así que cada paso revisa si ya está hecho (tabla, columna, índice, llave primaria, llave foránea) y
     * los pasos de datos van en una sola transacción (LegacyMembershipUpgrade::run).
     */
    public function up(): void
    {
        if (! Schema::hasTable('company_user')) {
            Schema::create('company_user', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('user_id');
                $table->boolean('active')->default(true);
                $table->boolean('is_seller')->default(false);
                $table->string('siigo_id')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();
            });
        }
        // Índices y llaves foráneas van aparte del CREATE en MySQL: también pueden haber quedado sin crear.
        if (! Schema::hasIndex('company_user', 'company_user_company_id_user_id_unique')) {
            Schema::table('company_user', fn (Blueprint $table) => $table->unique(['company_id', 'user_id']));
        }
        foreach (['company_id' => 'companies', 'user_id' => 'users'] as $column => $related) {
            if ($this->foreignKeyOn('company_user', $column) === null) {
                Schema::table('company_user', fn (Blueprint $table) => $table->foreign($column)->references('id')->on($related)->cascadeOnDelete());
            }
        }

        $this->addTeamColumns();
        LegacyMembershipUpgrade::run();
    }

    public function down(): void
    {
        // Las asignaciones vuelven al rol plantilla del mismo nombre y se borran las copias por empresa.
        foreach (DB::table('roles')->whereNotNull(self::TEAM)->get(['id', 'name', 'guard_name']) as $copy) {
            $templateId = DB::table('roles')->whereNull(self::TEAM)
                ->where(['name' => $copy->name, 'guard_name' => $copy->guard_name])->value('id');

            if (! $templateId) {
                // Rol creado solo en una empresa: queda como rol global con sus permisos.
                $templateId = DB::table('roles')->insertGetId([
                    'name' => $copy->name, 'guard_name' => $copy->guard_name, 'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('role_has_permissions')->insertUsing(
                    ['permission_id', 'role_id'],
                    DB::table('role_has_permissions')->where('role_id', $copy->id)->select('permission_id', DB::raw((int) $templateId))
                );
            }

            DB::table('model_has_roles')->where('role_id', $copy->id)->update(['role_id' => $templateId]);
        }
        DB::table('roles')->whereNotNull(self::TEAM)->delete();

        if (Schema::hasColumn('roles', Teams::TEMPLATE)) {
            Schema::table('roles', function (Blueprint $table) {
                $table->dropConstrainedForeignId(Teams::TEMPLATE);
            });
        }

        $this->dropTeamColumn('model_has_roles', 'role_id', 'roles', 'model_has_roles_role_model_type_primary');
        $this->dropTeamColumn('model_has_permissions', 'permission_id', 'permissions', 'model_has_permissions_permission_model_type_primary');

        if (Schema::hasColumn('roles', self::TEAM)) {
            Schema::table('roles', function (Blueprint $table) {
                $table->dropUnique([self::TEAM, 'name', 'guard_name']);
                $table->dropIndex('roles_team_foreign_key_index');
                $table->dropColumn(self::TEAM);
                $table->unique(['name', 'guard_name']);
            });
        }

        Schema::dropIfExists('company_user');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function addTeamColumns(): void
    {
        if (! Schema::hasColumn('roles', self::TEAM)) {
            Schema::table('roles', fn (Blueprint $table) => $table->unsignedBigInteger(self::TEAM)->nullable()->after('id'));
        }
        if (! Schema::hasIndex('roles', 'roles_team_foreign_key_index')) {
            Schema::table('roles', fn (Blueprint $table) => $table->index(self::TEAM, 'roles_team_foreign_key_index'));
        }
        // La única nueva entra antes de quitar la vieja: los roles nunca quedan sin regla de nombre único.
        if (! Schema::hasIndex('roles', 'roles_team_id_name_guard_name_unique')) {
            Schema::table('roles', fn (Blueprint $table) => $table->unique([self::TEAM, 'name', 'guard_name']));
        }
        if (Schema::hasIndex('roles', 'roles_name_guard_name_unique')) {
            Schema::table('roles', fn (Blueprint $table) => $table->dropUnique('roles_name_guard_name_unique'));
        }

        // Plantilla de la que salió cada copia: la copia sigue siéndolo aunque la empresa la renombre.
        if (! Schema::hasColumn('roles', Teams::TEMPLATE)) {
            Schema::table('roles', fn (Blueprint $table) => $table->unsignedBigInteger(Teams::TEMPLATE)->nullable()->after(self::TEAM));
        }
        if ($this->foreignKeyOn('roles', Teams::TEMPLATE) === null) {
            Schema::table('roles', fn (Blueprint $table) => $table->foreign(Teams::TEMPLATE)->references('id')->on('roles')->nullOnDelete());
        }

        $this->addTeamColumn('model_has_permissions', 'permission_id', 'permissions', 'model_has_permissions_permission_model_type_primary');
        $this->addTeamColumn('model_has_roles', 'role_id', 'roles', 'model_has_roles_role_model_type_primary');
    }

    /** Igual que permission:setup-teams: team_id entra a la llave primaria del pivote. Cada paso, si falta. */
    private function addTeamColumn(string $pivot, string $key, string $related, string $primary): void
    {
        if (! Schema::hasColumn($pivot, self::TEAM)) {
            // 0 = sin empresa, hasta que se llene con users.company_id.
            Schema::table($pivot, fn (Blueprint $table) => $table->unsignedBigInteger(self::TEAM)->default(0));
        }
        if (! Schema::hasIndex($pivot, $pivot.'_team_foreign_key_index')) {
            Schema::table($pivot, fn (Blueprint $table) => $table->index(self::TEAM, $pivot.'_team_foreign_key_index'));
        }

        $wanted = [self::TEAM, $key, 'model_id', 'model_type'];
        $current = $this->primaryColumns($pivot);
        if ($current !== $wanted) {
            // MySQL no deja quitar la llave primaria mientras la llave foránea la usa como índice.
            if ($fk = $this->foreignKeyOn($pivot, $key)) {
                Schema::table($pivot, fn (Blueprint $table) => $table->dropForeign($fk));
            }
            if ($current !== null) {
                Schema::table($pivot, fn (Blueprint $table) => $table->dropPrimary());
            }
            Schema::table($pivot, fn (Blueprint $table) => $table->primary($wanted, $primary));
        }
        if ($this->foreignKeyOn($pivot, $key) === null) {
            Schema::table($pivot, fn (Blueprint $table) => $table->foreign($key)->references('id')->on($related)->cascadeOnDelete());
        }
    }

    /** @return list<string>|null Columnas de la llave primaria, o null si la tabla no tiene. */
    private function primaryColumns(string $table): ?array
    {
        foreach (Schema::getIndexes($table) as $index) {
            if ($index['primary']) {
                return array_values($index['columns']);
            }
        }

        return null;
    }

    /** Nombre de la llave foránea sobre una sola columna, o null si no hay. */
    private function foreignKeyOn(string $table, string $column): ?string
    {
        foreach (Schema::getForeignKeys($table) as $fk) {
            if ($fk['columns'] === [$column]) {
                return $fk['name'];
            }
        }

        return null;
    }

    private function dropTeamColumn(string $pivot, string $key, string $related, string $primary): void
    {
        if (! Schema::hasColumn($pivot, self::TEAM)) {
            return;
        }

        // Sin equipos, una misma asignación en dos empresas sería la misma fila: se deja una.
        $keep = DB::table($pivot)->select($key, 'model_id', 'model_type', DB::raw('min('.self::TEAM.') as team'))
            ->groupBy($key, 'model_id', 'model_type')->get();
        foreach ($keep as $row) {
            DB::table($pivot)->where([$key => $row->{$key}, 'model_id' => $row->model_id, 'model_type' => $row->model_type])
                ->where(self::TEAM, '<>', $row->team)->delete();
        }

        Schema::table($pivot, function (Blueprint $table) use ($pivot, $key, $related, $primary) {
            $table->dropForeign([$key]);
            $table->dropPrimary();
            $table->dropIndex($pivot.'_team_foreign_key_index');
            $table->dropColumn(self::TEAM);
            $table->primary([$key, 'model_id', 'model_type'], $primary);
            $table->foreign($key)->references('id')->on($related)->cascadeOnDelete();
        });
    }
};
