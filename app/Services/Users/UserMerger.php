<?php

namespace App\Services\Users;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

/**
 * Une las cuentas duplicadas de una misma persona (antes había una por empresa) en una sola: la que queda recibe
 * las membresías, los roles por empresa y todo lo que apuntaba a las absorbidas. Las absorbidas no se borran:
 * quedan inactivas y con el correo liberado. Ningún registro cambia de empresa.
 */
final class UserMerger
{
    /**
     * Columnas con ids de usuario que no tienen llave foránea a users.id. Las que sí la tienen se leen del esquema.
     * Se omiten las de texto (fixed_assets.created_by, period_locks.locked_by): guardan nombres, no ids.
     */
    public const EXTRA_COLUMNS = [
        'backups.user_id',
        'bank_statements.created_by',
        'dian_inbox_syncs.user_id',
        'expense_supports.user_id',
        'journal_entries.annulled_by',
        'payroll_runs.created_by',
        'purchase_documents.annulled_by',
        'receipts.annulled_by',
        'sales_documents.annulled_by',
    ];

    /** Se tratan aparte: las membresías y roles se pasan por empresa; las sesiones se cierran. */
    /** Correo que reciben las cuentas absorbidas: `fusionado+<id>@dominio`. Nadie más puede usarlo. */
    public const ABSORBED_PREFIX = 'fusionado+';

    private const HANDLED = ['company_user.user_id', 'sessions.user_id'];

    private const ROLE_TABLES = ['model_has_roles' => 'role_id', 'model_has_permissions' => 'permission_id'];

    /** @var list<string>|null */
    private ?array $columns = null;

    /**
     * Grupos a unificar: los explícitos y, para el resto, los usuarios con la misma identificación (cédula). Un
     * grupo explícito reemplaza al de cédula que contenga alguno de sus ids. No cambia nada.
     *
     * @param  list<array{keep:int, absorb:list<int>, email?:?string}>  $explicit
     * @return array{generado:string, grupos:list<array<string, mixed>>}
     */
    public function plan(array $explicit = []): array
    {
        $explicit = $this->validateGroups($explicit);
        $taken = collect($explicit)->flatMap(fn ($g) => [$g['keep'], ...$g['absorb']])->all();

        $grupos = [];
        foreach ($explicit as $g) {
            $grupos[] = ['origen' => 'explicito', 'identificacion' => null] + $g;
        }

        $byId = $this->duplicatesByIdentification()
            ->reject(fn (Collection $users) => $users->pluck('id')->intersect($taken)->isNotEmpty());

        foreach ($byId as $identification => $users) {
            $keep = $users->sort(fn (User $a, User $b) => [$b->last_login_at?->getTimestamp() ?? -1, $a->id] <=> [$a->last_login_at?->getTimestamp() ?? -1, $b->id])->first();
            $grupos[] = [
                'origen' => 'cedula', 'identificacion' => (string) $identification, 'keep' => $keep->id,
                'absorb' => $users->pluck('id')->reject(fn ($id) => $id === $keep->id)->sort()->values()->all(), 'email' => null,
            ];
        }

        foreach ($grupos as &$grupo) {
            $grupo['usuarios'] = array_map(fn (int $id) => $this->describe($id), [$grupo['keep'], ...$grupo['absorb']]);
        }

        return ['generado' => now()->toIso8601String(), 'grupos' => $grupos];
    }

    /**
     * Pasa a $keepId lo de los absorbidos y los desactiva. Si dos del grupo tienen membresía en la misma empresa no
     * toca nada y lanza una excepción. Con $newEmail, el que queda toma ese correo (puede ser el de un absorbido).
     *
     * @param  list<int>  $absorbIds
     * @return array<string, int> filas movidas por tabla.columna
     */
    public function merge(int $keepId, array $absorbIds, ?string $newEmail = null): array
    {
        $absorbIds = array_values(array_unique(array_map('intval', $absorbIds)));
        $ids = [$keepId, ...$absorbIds];
        if ($absorbIds === [] || in_array($keepId, $absorbIds, true)) {
            throw new InvalidArgumentException("Grupo inválido: el usuario $keepId no puede absorberse a sí mismo ni quedar sin absorbidos.");
        }
        $users = User::query()->whereIn('id', $ids)->get()->keyBy('id');
        if ($users->count() !== count($ids)) {
            throw new InvalidArgumentException('No existen los usuarios '.implode(', ', array_diff($ids, $users->keys()->all())).'.');
        }
        if (! $users[$keepId]->active || $this->isAbsorbed($users[$keepId])) {
            throw new InvalidArgumentException("El usuario $keepId está inactivo o ya fue unificado: no puede quedar como el que se conserva.");
        }
        $absorbed = array_values(array_filter($absorbIds, fn (int $id) => $this->isAbsorbed($users[$id])));
        if ($absorbed !== []) {
            throw new InvalidArgumentException('Los usuarios '.implode(', ', $absorbed).' ya fueron unificados.');
        }
        $this->assertNoConflict($ids);
        $newEmail = $newEmail === null ? null : Str::lower(trim($newEmail));
        if ($newEmail !== null && User::query()->where('email', $newEmail)->whereNotIn('id', $ids)->exists()) {
            throw new RuntimeException("El correo $newEmail ya es de un usuario que no está en el grupo.");
        }

        return DB::transaction(function () use ($keepId, $absorbIds, $users, $newEmail) {
            $counts = [];
            foreach ($this->columns() as $column) {
                [$table, $col] = explode('.', $column);
                $moved = DB::table($table)->whereIn($col, $absorbIds)->update([$col => $keepId]);
                if ($moved > 0) {
                    $counts[$column] = $moved;
                }
            }

            $counts += $this->moveRoles($keepId, $absorbIds);
            $counts['company_user.user_id'] = DB::table('company_user')->whereIn('user_id', $absorbIds)->update(['user_id' => $keepId, 'updated_at' => now()]);
            if (Schema::hasTable('sessions')) {
                $counts['sessions (cerradas)'] = DB::table('sessions')->whereIn('user_id', $absorbIds)->delete();
            }

            foreach ($absorbIds as $id) {
                $user = $users[$id];
                $domain = Str::contains($user->email, '@') ? Str::lower(Str::afterLast($user->email, '@')) : 'fusionado.invalid';
                $user->forceFill(['active' => false, 'email' => self::ABSORBED_PREFIX."{$id}@{$domain}", 'remember_token' => Str::random(60)])->save();
            }
            if ($newEmail !== null) {
                $users[$keepId]->forceFill(['email' => $newEmail])->save();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            return array_filter($counts);
        });
    }

    /**
     * Usuarios vigentes (activos y no absorbidos antes) que comparten identificación (cédula), por identificación.
     * Los absorbidos quedan inactivos: así un plan nuevo no vuelve a formar el grupo ni deshace una unificación.
     *
     * @return Collection<string, Collection<int, User>>
     */
    public function duplicatesByIdentification(): Collection
    {
        return $this->eligible(User::query())->whereNotNull('identification')
            ->get(['id', 'name', 'email', 'identification', 'last_login_at'])
            ->filter(fn (User $u) => trim((string) $u->identification) !== '')
            ->groupBy(fn (User $u) => trim((string) $u->identification))
            ->filter(fn (Collection $users) => $users->count() > 1)
            ->sortKeys();
    }

    /**
     * Revisa un plan leído de JSON (pudo editarse a mano) con las mismas reglas que `plan()`. Lanza
     * InvalidArgumentException si algún grupo no sirve; los conflictos de membresía se revisan grupo por grupo al aplicar.
     *
     * @param  array<string, mixed>  $plan
     */
    public function validatePlan(array $plan): void
    {
        if (! isset($plan['grupos']) || ! is_array($plan['grupos'])) {
            throw new InvalidArgumentException('El plan no tiene grupos.');
        }
        foreach ($plan['grupos'] as $g) {
            if (! is_array($g) || ! isset($g['keep'], $g['absorb']) || ! is_numeric($g['keep']) || ! is_array($g['absorb'])) {
                throw new InvalidArgumentException('El plan tiene un grupo sin keep o absorb.');
            }
        }
        $this->validateGroups(array_map(fn ($g) => ['keep' => $g['keep'], 'absorb' => $g['absorb'], 'email' => $g['email'] ?? null], $plan['grupos']));
    }

    /**
     * Columnas «tabla.columna» con ids de usuario que se pasan al que queda: llaves foráneas a users.id y
     * EXTRA_COLUMNS que existan.
     *
     * @return list<string>
     */
    public function columns(): array
    {
        if ($this->columns !== null) {
            return $this->columns;
        }

        $columns = [];
        // Solo la base de esta conexión: sin esquema, MySQL lista las tablas de todas las bases del servidor.
        foreach (Schema::getTableListing(Schema::getCurrentSchemaListing(), schemaQualified: false) as $table) {
            foreach (Schema::getForeignKeys($table) as $fk) {
                if ($fk['foreign_table'] === 'users' && $fk['foreign_columns'] === ['id'] && count($fk['columns']) === 1) {
                    $columns[] = "$table.{$fk['columns'][0]}";
                }
            }
        }
        foreach (self::EXTRA_COLUMNS as $column) {
            [$table, $col] = explode('.', $column);
            if (Schema::hasColumn($table, $col)) {
                $columns[] = $column;
            }
        }

        $columns = array_values(array_diff(array_unique($columns), self::HANDLED));
        sort($columns);

        return $this->columns = $columns;
    }

    /**
     * @param  list<array{keep:int|string, absorb:list<int|string>, email?:?string}>  $groups
     * @return list<array{keep:int, absorb:list<int>, email:?string}>
     */
    private function validateGroups(array $groups): array
    {
        $seen = [];
        $out = [];
        foreach ($groups as $g) {
            $keep = (int) $g['keep'];
            $absorb = array_values(array_map('intval', $g['absorb'] ?? []));
            $email = isset($g['email']) && $g['email'] !== '' ? Str::lower(trim($g['email'])) : null;
            if ($absorb === []) {
                throw new InvalidArgumentException("El grupo de $keep no tiene usuarios para absorber.");
            }
            if ($email !== null && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException("Correo inválido para el grupo de $keep: $email.");
            }
            foreach ([$keep, ...$absorb] as $id) {
                if (isset($seen[$id])) {
                    throw new InvalidArgumentException("El usuario $id está en más de un grupo.");
                }
                $seen[$id] = true;
            }
            $out[] = ['keep' => $keep, 'absorb' => $absorb, 'email' => $email];
        }

        $missing = array_diff(array_keys($seen), User::query()->whereIn('id', array_keys($seen))->pluck('id')->all());
        if ($missing !== []) {
            throw new InvalidArgumentException('No existen los usuarios '.implode(', ', $missing).'.');
        }
        $ineligible = array_diff(array_keys($seen), $this->eligible(User::query()->whereIn('id', array_keys($seen)))->pluck('id')->all());
        if ($ineligible !== []) {
            throw new InvalidArgumentException('Los usuarios '.implode(', ', $ineligible).' están inactivos o ya fueron unificados; no pueden estar en un grupo.');
        }

        return $out;
    }

    /** @param list<int> $ids */
    private function assertNoConflict(array $ids): void
    {
        $repeated = DB::table('company_user')->whereIn('user_id', $ids)
            ->groupBy('company_id')->havingRaw('count(*) > 1')->pluck('company_id');
        if ($repeated->isNotEmpty()) {
            $names = Company::query()->whereIn('id', $repeated)->orderBy('id')->pluck('business_name')->implode(', ');
            throw new RuntimeException('Conflicto: los usuarios '.implode(', ', $ids)." tienen membresía en la misma empresa ($names). No se unifica el grupo.");
        }
    }

    /**
     * Roles y permisos directos de los absorbidos pasan al que queda; en cada empresa donde un absorbido tenía
     * roles, el que queda termina con exactamente esos (los suyos de esa empresa, sin membresía, se descartan).
     *
     * @param  list<int>  $absorbIds
     * @return array<string, int>
     */
    private function moveRoles(int $keepId, array $absorbIds): array
    {
        $morph = (new User)->getMorphClass();
        $teamKey = app(PermissionRegistrar::class)->teamsKey;
        $counts = [];

        foreach (self::ROLE_TABLES as $table => $key) {
            $rows = DB::table($table)->where('model_type', $morph)->whereIn('model_id', $absorbIds)->get();
            if ($rows->isEmpty()) {
                continue;
            }
            $teams = $rows->pluck($teamKey)->filter(fn ($t) => $t !== null)->unique()->values()->all();
            DB::table($table)->where('model_type', $morph)->where('model_id', $keepId)->whereIn($teamKey, $teams)->delete();
            DB::table($table)->insertOrIgnore($rows->map(fn ($r) => [
                $teamKey => $r->{$teamKey}, $key => $r->{$key}, 'model_type' => $morph, 'model_id' => $keepId,
            ])->all());
            DB::table($table)->where('model_type', $morph)->whereIn('model_id', $absorbIds)->delete();
            $counts["$table.model_id"] = $rows->count();
        }

        return $counts;
    }

    /** Solo usuarios activos y que no sean absorbidos de una unificación anterior. */
    private function eligible(Builder $query): Builder
    {
        return $query->where('active', true)->where('email', 'not like', self::ABSORBED_PREFIX.'%');
    }

    private function isAbsorbed(User $user): bool
    {
        return self::isAbsorbedEmail((string) $user->email);
    }

    public static function isAbsorbedEmail(string $email): bool
    {
        return Str::startsWith(Str::lower(trim($email)), self::ABSORBED_PREFIX);
    }

    /** Un usuario para el plan: empresas con su rol, último ingreso y cuántas filas lo referencian. */
    private function describe(int $id): array
    {
        $user = User::query()->findOrFail($id);
        $morph = $user->getMorphClass();
        $teamKey = app(PermissionRegistrar::class)->teamsKey;
        $roles = DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', $morph)->where('model_has_roles.model_id', $id)
            ->get(["model_has_roles.$teamKey as team", 'roles.name'])->groupBy('team');

        $empresas = $user->memberships()->with('company:id,business_name')->orderBy('company_id')->get()
            ->map(fn ($m) => [
                'id' => $m->company_id, 'empresa' => $m->company?->business_name, 'activa' => $m->active,
                'rol' => ($roles[$m->company_id] ?? collect())->pluck('name')->sort()->implode(', '),
            ])->all();

        $referencias = 0;
        foreach ($this->columns() as $column) {
            [$table, $col] = explode('.', $column);
            $referencias += DB::table($table)->where($col, $id)->count();
        }

        return [
            'id' => $id, 'nombre' => $user->name, 'correo' => $user->email, 'identificacion' => $user->identification,
            'activo' => (bool) $user->active, 'last_login_at' => $user->last_login_at?->toDateTimeString(),
            'empresas' => $empresas, 'referencias' => $referencias,
        ];
    }
}
