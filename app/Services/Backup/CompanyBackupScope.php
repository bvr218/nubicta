<?php

namespace App\Services\Backup;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

final class CompanyBackupScope
{
    private array $columns = [];

    private array $foreignKeys = [];

    private array $tables = [];

    private int $alias = 0;

    /** @param list<string> $tables */
    public function __construct(array $tables)
    {
        $this->tables = array_fill_keys($tables, true);
    }

    /** @return array<string, 'company'|'related'|'pivot'> */
    public function tenantTables(): array
    {
        $owned = [];
        foreach (array_keys($this->tables) as $table) {
            $kind = $this->ownershipKind($table);
            if ($kind !== null) {
                $owned[$table] = $kind;
            }
        }

        return $owned;
    }

    public function query(string $table, int $companyId): Builder
    {
        $alias = 'tenant_scope_root';
        $query = DB::table("$table as $alias")->select("$alias.*");
        $this->applyOwnership($query, $table, $alias, $companyId, [$table]);

        return $query;
    }

    /** @param array<string, 'company'|'related'|'pivot'> $tenantTables */
    public function deletionOrder(array $tenantTables): array
    {
        return array_reverse($this->insertionOrder($tenantTables));
    }

    /** @param array<string, 'company'|'related'|'pivot'> $tenantTables */
    public function insertionOrder(array $tenantTables): array
    {
        $ordered = [];
        $visited = [];
        $visiting = [];
        $visit = function (string $table) use (&$visit, &$ordered, &$visited, &$visiting, $tenantTables): void {
            if (isset($visited[$table]) || isset($visiting[$table])) {
                return;
            }
            $visiting[$table] = true;
            if (in_array($table, ['model_has_roles', 'model_has_permissions'], true) && isset($tenantTables['users'])) {
                $visit('users');
            }
            foreach ($this->foreignKeys($table) as $foreignKey) {
                $parent = $foreignKey['foreign_table'];
                if ($parent !== $table && isset($tenantTables[$parent])) {
                    $visit($parent);
                }
            }
            unset($visiting[$table]);
            $visited[$table] = true;
            $ordered[] = $table;
        };
        foreach (array_keys($tenantTables) as $table) {
            $visit($table);
        }

        return $ordered;
    }

    private function ownershipKind(string $table, array $seen = []): ?string
    {
        if (! isset($this->tables[$table]) || in_array($table, $seen, true)) {
            return null;
        }
        if ($table === 'companies' || in_array('company_id', $this->columns($table), true)) {
            return 'company';
        }
        if (in_array($table, ['model_has_roles', 'model_has_permissions'], true)) {
            return 'pivot';
        }
        $seen[] = $table;
        foreach ($this->foreignKeys($table) as $foreignKey) {
            if ($this->ownershipKind($foreignKey['foreign_table'], $seen) !== null) {
                return 'related';
            }
        }

        return null;
    }

    private function applyOwnership(Builder $query, string $table, string $alias, int $companyId, array $seen): void
    {
        $query->where(function (Builder $owned) use ($table, $alias, $companyId, $seen) {
            if ($table === 'companies') {
                $owned->where("$alias.id", $companyId);

                return;
            }
            if ($table === 'users' && Schema::hasColumn('users', 'is_superadmin')) {
                $owned->where("$alias.company_id", $companyId)->where("$alias.is_superadmin", false);

                return;
            }
            if ($table === 'company_user' && Schema::hasColumn('users', 'is_superadmin')) {
                $owned->where("$alias.company_id", $companyId)->whereNotExists(function (Builder $users) use ($alias) {
                    $users->selectRaw('1')->from('users as tenant_scope_user')
                        ->whereColumn('tenant_scope_user.id', "$alias.user_id")
                        ->where('tenant_scope_user.is_superadmin', true);
                });

                return;
            }
            if (in_array('company_id', $this->columns($table), true)) {
                $owned->where("$alias.company_id", $companyId);

                return;
            }

            $hasPredicate = false;
            $orWhere = function (callable $predicate) use ($owned, &$hasPredicate) {
                $hasPredicate ? $owned->orWhere($predicate) : $owned->where($predicate);
                $hasPredicate = true;
            };

            if (in_array($table, ['model_has_roles', 'model_has_permissions'], true)
                && in_array('model_id', $this->columns($table), true)
                && in_array('model_type', $this->columns($table), true)) {
                $orWhere(function (Builder $q) use ($alias, $companyId, $table) {
                    $q->where("$alias.model_type", (new User)->getMorphClass())
                        ->whereExists(function (Builder $users) use ($alias, $companyId) {
                            $users->selectRaw('1')->from('users as tenant_scope_user')
                                ->whereColumn('tenant_scope_user.id', "$alias.model_id")
                                ->where('tenant_scope_user.company_id', $companyId);
                            if (Schema::hasColumn('users', 'is_superadmin')) {
                                $users->where('tenant_scope_user.is_superadmin', false);
                            }
                        });
                    $teamKey = app(PermissionRegistrar::class)->teamsKey;
                    if (in_array($teamKey, $this->columns($table), true)) {
                        $q->where("$alias.$teamKey", $companyId);
                    }
                });
            }

            foreach ($this->foreignKeys($table) as $foreignKey) {
                $parent = $foreignKey['foreign_table'];
                if (! isset($this->tables[$parent]) || in_array($parent, $seen, true)) {
                    continue;
                }
                $childColumns = $foreignKey['columns'];
                $parentColumns = $foreignKey['foreign_columns'];
                if ($childColumns === [] || count($childColumns) !== count($parentColumns)) {
                    continue;
                }

                $orWhere(function (Builder $q) use ($parent, $childColumns, $parentColumns, $alias, $companyId, $seen) {
                    $parentAlias = 'tenant_scope_'.$this->alias++;
                    $q->whereExists(function (Builder $parentQuery) use ($parent, $parentAlias, $childColumns, $parentColumns, $alias, $companyId, $seen) {
                        $parentQuery->selectRaw('1')->from("$parent as $parentAlias");
                        foreach ($childColumns as $index => $column) {
                            $parentQuery->whereColumn("$parentAlias.{$parentColumns[$index]}", "$alias.$column");
                        }
                        $this->applyOwnership($parentQuery, $parent, $parentAlias, $companyId, [...$seen, $parent]);
                    });
                });
            }

            if (! $hasPredicate) {
                $owned->whereRaw('1 = 0');
            }
        });
    }

    private function columns(string $table): array
    {
        return $this->columns[$table] ??= Schema::getColumnListing($table);
    }

    /** @return list<array{foreign_table:string,columns:list<string>,foreign_columns:list<string>}> */
    private function foreignKeys(string $table): array
    {
        if (isset($this->foreignKeys[$table])) {
            return $this->foreignKeys[$table];
        }

        return $this->foreignKeys[$table] = array_map(fn (array $foreignKey) => [
            'foreign_table' => $foreignKey['foreign_table'],
            'columns' => $foreignKey['columns'],
            'foreign_columns' => $foreignKey['foreign_columns'],
        ], Schema::getForeignKeys($table));
    }
}
