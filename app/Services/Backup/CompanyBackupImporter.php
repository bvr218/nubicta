<?php

namespace App\Services\Backup;

use App\Events\BackupRestored;
use App\Models\Backup;
use App\Models\Company;
use App\Models\User;
use App\Support\Multiempresa\Teams;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use ZipArchive;

/** Restaura únicamente los datos y archivos de la empresa destino. */
class CompanyBackupImporter extends BackupImporter
{
    public static function companyEpochKey(int $companyId): string
    {
        return (string) config('backup.epoch_key', 'backup:restore_epoch').':company:'.$companyId;
    }

    public function inspectForCompany(
        string $zipPath,
        string $password,
        Company $company,
    ): array {
        $manifest = parent::inspect($zipPath, $password);
        $targetNit = $this->normalizeNit($company->nit);
        if ($targetNit === '') {
            throw new RuntimeException('La empresa destino no tiene un NIT válido.');
        }
        $source = $this->sourceCompanyByNit($zipPath, $password, $targetNit);
        $manifest['_restore_scope'] = 'company';
        $manifest['_source_company_id'] = (int) $source['id'];
        $manifest['company'] = [
            ...($manifest['company'] ?? []),
            'id' => $source['id'],
            'name' => $source['business_name'] ?? $manifest['company']['name'] ?? null,
            'nit' => $source['nit'],
        ];

        return $manifest;
    }

    public function importForCompany(
        Backup $backup,
        string $zipPath,
        string $password,
        User $restorer,
        string $restorerPassword,
        int $companyId,
    ): void {
        $company = Company::query()->findOrFail($companyId);
        $manifest = $this->inspectForCompany($zipPath, $password, $company);
        $zip = $this->open($zipPath, $password);
        $codec = SecretCodec::current();
        $me = (array) DB::table('users')->where('id', $restorer->id)->first();
        if ($me === []) {
            $zip->close();
            throw new RuntimeException('No se encontró el usuario que inició la restauración.');
        }

        $exporter = app(CompanyBackupExporter::class);
        $localTables = array_flip($exporter->tables());
        $scope = new CompanyBackupScope(array_keys($localTables));
        $tenantTables = $scope->tenantTables();
        $sealed = SealedColumns::map();
        $skipped = [];
        $rows = 0;
        $sourceCompanyId = (int) ($manifest['_source_company_id'] ?? 0);
        if ($sourceCompanyId < 1) {
            $zip->close();
            throw new RuntimeException('No se pudo determinar la empresa de origen del respaldo.');
        }
        $oldLocalFiles = [];
        $oldPublicFiles = [];
        $idMap = [];
        $sharedIdMap = $this->sharedIdMap($manifest, $zip, $companyId);

        try {
            $tableData = [];
            foreach ($manifest['tables'] as $table => $info) {
                if (! isset($localTables[$table], $tenantTables[$table])) {
                    $skipped[] = $table;

                    continue;
                }
                $info['scope'] ??= $tenantTables[$table];
                if ($info['scope'] !== $tenantTables[$table]) {
                    throw new RuntimeException("El alcance de la tabla $table no coincide con este sistema.");
                }
                $tableData[$table] = $info;
            }

            $restoreTables = array_intersect_key($tenantTables, $tableData);
            $allowedRows = $this->assertCompanyScope($zip, $tableData, $scope, $restoreTables, $sourceCompanyId);
            $this->assertNoCrossCompanyUserCollision($zip, $tableData, $allowedRows, $companyId);

            $driver = DB::connection()->getDriverName();
            if ($driver === 'mysql') {
                DB::statement('SET FOREIGN_KEY_CHECKS=0');
            }

            try {
                $user = DB::transaction(function () use (
                    $zip,
                    $tableData,
                    $scope,
                    $tenantTables,
                    $restoreTables,
                    $allowedRows,
                    $companyId,
                    $sourceCompanyId,
                    $sharedIdMap,
                    $me,
                    $sealed,
                    $codec,
                    &$oldLocalFiles,
                    &$oldPublicFiles,
                    &$idMap,
                    &$skipped,
                    &$rows,
                ) {
                    if (DB::connection()->getDriverName() === 'sqlite') {
                        DB::statement('PRAGMA defer_foreign_keys=ON');
                    }
                    foreach ($tableData as $table => $info) {
                        foreach ($scope->query($table, $companyId)->cursor() as $row) {
                            $this->collectPaths($table, (array) $row, $oldLocalFiles, $oldPublicFiles);
                        }
                        if ($table === 'companies') {
                            continue;
                        }
                    }

                    foreach ($scope->deletionOrder($restoreTables) as $table) {
                        if ($table !== 'companies') {
                            $scope->query($table, $companyId)->delete();
                        }
                    }

                    $idMap = $this->buildIdMap($zip, $tableData, $allowedRows, $companyId, $sourceCompanyId);
                    $insertOrder = $scope->insertionOrder($restoreTables);

                    foreach ($insertOrder as $table) {
                        if (! isset($tableData[$table])) {
                            continue;
                        }

                        $columns = array_flip(Schema::getColumnListing($table));
                        $modes = $sealed[$table] ?? [];
                        $stream = $zip->getStream("data/$table.jsonl");
                        if ($stream === false) {
                            throw new RuntimeException("Al respaldo le falta la tabla $table.");
                        }
                        try {
                            while (($line = fgets($stream)) !== false) {
                                $row = json_decode($line, true);
                                if (! is_array($row)) {
                                    throw new RuntimeException("El archivo de datos de $table está dañado.");
                                }
                                $row = array_intersect_key($row, $columns);
                                if (! isset($allowedRows[$table][$this->rowKey($table, $row)])) {
                                    continue;
                                }
                                $row = $this->remapRow(
                                    $table,
                                    $row,
                                    $idMap,
                                    $sharedIdMap,
                                    $tenantTables,
                                    $sourceCompanyId,
                                    $companyId,
                                );
                                if ($row === null) {
                                    $skipped[] = "$table (referencia compartida inexistente)";

                                    continue;
                                }
                                if ($table === 'users' && isset($columns['is_superadmin'])) {
                                    $row['is_superadmin'] = false;
                                }
                                foreach ($row as $key => $value) {
                                    if (is_string($value)) {
                                        $row[$key] = match ($modes[$key] ?? null) {
                                            'all' => $codec->sealAll($value),
                                            'markers' => $codec->seal($value),
                                            default => $codec->reveal($value),
                                        };
                                    }
                                }

                                if ($table === 'companies') {
                                    $id = $row['id'];
                                    unset($row['id']);
                                    DB::table('companies')->where('id', $id)->update($row);
                                } else {
                                    DB::table($table)->insert($row);
                                }
                                $rows++;
                            }
                        } finally {
                            fclose($stream);
                        }
                    }

                    return $this->keepRestorer($me, $companyId);
                });
            } finally {
                if ($driver === 'mysql') {
                    DB::statement('SET FOREIGN_KEY_CHECKS=1');
                }
            }

            DB::table('users')->where('company_id', $companyId)->update(['remember_token' => null]);
            $files = $this->restoreFiles(
                $zip,
                $manifest,
                $codec,
                $sourceCompanyId,
                $companyId,
                $oldLocalFiles,
                $oldPublicFiles,
            );
            Cache::forever(self::companyEpochKey($companyId), now()->timestamp);
            event(new BackupRestored($user, $restorerPassword, $manifest));

            $backup->update([
                'status' => 'listo',
                'finished_at' => now(),
                'summary' => [
                    'empresa' => $manifest['company']['name'] ?? null,
                    'origen' => $manifest['edition'] ?? null,
                    'fecha' => $manifest['created_at'] ?? null,
                    'filas' => $rows,
                    'archivos' => $files,
                    'omitidas' => array_values(array_unique($skipped)),
                ],
            ]);
        } finally {
            $zip->close();
        }
    }

    private function assertCompanyScope(
        ZipArchive $zip,
        array $tableData,
        CompanyBackupScope $scope,
        array $restoreTables,
        int $sourceCompanyId,
    ): array {
        $allowedRows = [];
        $ownedKeys = [];
        $foreignKeys = [];
        foreach (array_keys($restoreTables) as $table) {
            $foreignKeys[$table] = Schema::getForeignKeys($table);
        }
        $parentKeys = [];
        foreach ($foreignKeys as $childForeignKeys) {
            foreach ($childForeignKeys as $foreignKey) {
                if (isset($restoreTables[$foreignKey['foreign_table']])) {
                    $parentKeys[$foreignKey['foreign_table']][] = $foreignKey['foreign_columns'];
                }
            }
        }

        foreach ($scope->insertionOrder($restoreTables) as $table) {
            if (! isset($tableData[$table])) {
                continue;
            }
            $stream = $zip->getStream("data/$table.jsonl");
            if ($stream === false) {
                throw new RuntimeException("Al respaldo le falta la tabla $table.");
            }
            try {
                while (($line = fgets($stream)) !== false) {
                    $row = json_decode($line, true);
                    if (! is_array($row)) {
                        throw new RuntimeException("El archivo de datos de $table está dañado.");
                    }

                    $kind = $restoreTables[$table];
                    if ($table === 'users' && (
                        filter_var($row['is_superadmin'] ?? false, FILTER_VALIDATE_BOOLEAN)
                        || (! empty($row['email']) && DB::table('users')->where('is_superadmin', true)
                            ->whereRaw('LOWER(email) = ?', [mb_strtolower((string) $row['email'])])->exists())
                    )) {
                        continue;
                    }
                    if ($kind === 'company') {
                        if ($table === 'companies' && (int) ($row['id'] ?? 0) !== $sourceCompanyId) {
                            continue;
                        }
                        if ($table !== 'companies' && (int) ($row['company_id'] ?? 0) !== $sourceCompanyId) {
                            continue;
                        }
                        if ($table === 'company_user'
                            && ! isset($ownedKeys['users']['id'][(string) ($row['user_id'] ?? '')])) {
                            continue;
                        }
                    } elseif ($kind === 'pivot') {
                        if (($row['model_type'] ?? null) !== (new User)->getMorphClass()) {
                            continue;
                        }
                        $teamKey = app(PermissionRegistrar::class)->teamsKey;
                        if (array_key_exists($teamKey, $row) && (int) $row[$teamKey] !== $sourceCompanyId) {
                            continue;
                        }
                        if (! isset($ownedKeys['users']['id'][(string) ($row['model_id'] ?? '')])) {
                            continue;
                        }
                    } else {
                        $hasScopedReference = false;
                        $belongs = true;
                        foreach ($foreignKeys[$table] as $foreignKey) {
                            $parent = $foreignKey['foreign_table'];
                            if (! isset($restoreTables[$parent])) {
                                continue;
                            }
                            $hasScopedReference = true;
                            $signature = implode(',', $foreignKey['foreign_columns']);
                            $values = array_map(fn ($column) => $row[$column] ?? null, $foreignKey['columns']);
                            if (in_array(null, $values, true)) {
                                continue;
                            }
                            if (! isset($ownedKeys[$parent][$signature][json_encode($values)])) {
                                $belongs = false;
                            }
                        }
                        if (! $hasScopedReference || ! $belongs) {
                            continue;
                        }
                    }

                    $allowedRows[$table][$this->rowKey($table, $row)] = true;
                    foreach ($parentKeys[$table] ?? [] as $columns) {
                        $signature = implode(',', $columns);
                        $values = array_map(fn ($column) => $row[$column] ?? null, $columns);
                        if (! in_array(null, $values, true)) {
                            $ownedKeys[$table][$signature][json_encode($values)] = true;
                        }
                    }
                    if (in_array('id', Schema::getColumnListing($table), true) && isset($row['id'])) {
                        $ownedKeys[$table]['id'][(string) $row['id']] = true;
                    }
                }
            } finally {
                fclose($stream);
            }
        }

        return $allowedRows;
    }

    private function assertNoCrossCompanyUserCollision(ZipArchive $zip, array $tableData, array $allowedRows, int $companyId): void
    {
        if (! isset($tableData['users'])) {
            return;
        }
        $stream = $zip->getStream('data/users.jsonl');
        if ($stream === false) {
            throw new RuntimeException('Al respaldo le falta la tabla users.');
        }
        try {
            while (($line = fgets($stream)) !== false) {
                $row = json_decode($line, true);
                if (! is_array($row) || empty($row['email'])) {
                    continue;
                }
                if (! isset($allowedRows['users'][$this->rowKey('users', $row)])) {
                    continue;
                }
                if (DB::table('users')->where('email', $row['email'])->where(function ($query) use ($companyId) {
                    $query->whereNull('company_id')->orWhere('company_id', '!=', $companyId);
                })->exists()) {
                    throw new RuntimeException('El respaldo contiene un usuario cuyo correo ya pertenece a otra empresa.');
                }
            }
        } finally {
            fclose($stream);
        }
    }

    private function buildIdMap(ZipArchive $zip, array $tableData, array $allowedRows, int $companyId, int $sourceCompanyId): array
    {
        $map = ['companies' => [$sourceCompanyId => $companyId]];
        foreach ($tableData as $table => $info) {
            if (! in_array('id', Schema::getColumnListing($table), true)) {
                continue;
            }
            if ($table === 'companies') {
                continue;
            }

            $nextId = ((int) DB::table($table)->max('id')) + 1;
            $stream = $zip->getStream("data/$table.jsonl");
            if ($stream === false) {
                throw new RuntimeException("Al respaldo le falta la tabla $table.");
            }
            try {
                $sourceIds = [];
                $maxSourceId = 0;
                while (($line = fgets($stream)) !== false) {
                    $row = json_decode($line, true);
                    if (is_array($row) && isset($row['id'])
                        && isset($allowedRows[$table][$this->rowKey($table, $row)])) {
                        $sourceIds[] = (string) $row['id'];
                        $maxSourceId = max($maxSourceId, (int) $row['id']);
                    }
                }
                $nextId = max($nextId, $maxSourceId + 1);
                $mapBatch = function (array $ids) use ($table, &$map, &$nextId): void {
                    $ids = array_values(array_unique($ids));
                    $existing = array_fill_keys(
                        DB::table($table)->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (string) $id)->all(),
                        true,
                    );
                    foreach ($ids as $sourceId) {
                        if (isset($map[$table][$sourceId])) {
                            continue;
                        }
                        $targetId = $sourceId;
                        if (isset($existing[(string) $sourceId])) {
                            $targetId = $nextId++;
                        }
                        $map[$table][$sourceId] = $targetId;
                    }
                };
                foreach (array_chunk($sourceIds, 500) as $ids) {
                    $mapBatch($ids);
                }
            } finally {
                fclose($stream);
            }
        }

        return $map;
    }

    private function sharedIdMap(array $manifest, ZipArchive $zip, ?int $companyId = null): array
    {
        $map = ['roles' => [], 'permissions' => []];
        $findTargetId = function (string $type, array $item) use ($companyId) {
            if ($type === 'roles' && $companyId !== null) {
                $teamKey = app(PermissionRegistrar::class)->teamsKey;
                if (Schema::hasColumn('roles', $teamKey)) {
                    return Teams::companyRole(
                        (string) $item['name'],
                        $companyId,
                        (string) ($item['guard_name'] ?? 'web'),
                    )?->getKey();
                }
            }

            $query = DB::table($type)->where('name', $item['name']);
            if (isset($item['guard_name'])) {
                $query->where('guard_name', $item['guard_name']);
            }

            return $query->value('id');
        };

        foreach (['roles', 'permissions'] as $type) {
            foreach (($manifest['shared'][$type] ?? []) as $sourceId => $item) {
                if (! is_array($item) || ! isset($item['name'])) {
                    continue;
                }
                $targetId = $findTargetId($type, $item);
                if ($targetId !== null) {
                    $map[$type][(string) $sourceId] = $targetId;
                }
            }
            if (isset($manifest['tables'][$type])) {
                $stream = $zip->getStream("data/$type.jsonl");
                if ($stream === false) {
                    throw new RuntimeException("Al respaldo le falta la tabla $type.");
                }
                try {
                    while (($line = fgets($stream)) !== false) {
                        $row = json_decode($line, true);
                        if (! is_array($row) || ! isset($row['id'], $row['name'])) {
                            continue;
                        }
                        $targetId = $findTargetId($type, $row);
                        if ($targetId !== null) {
                            $map[$type][(string) $row['id']] = $targetId;
                        }
                    }
                } finally {
                    fclose($stream);
                }
            }
        }

        return $map;
    }

    private function remapRow(
        string $table,
        array $row,
        array $idMap,
        array $sharedIdMap,
        array $tenantTables,
        int $sourceCompanyId,
        int $companyId,
    ): ?array {
        if ($table === 'companies') {
            $row['id'] = $companyId;
        } elseif (isset($row['id'], $idMap[$table][(string) $row['id']])) {
            $row['id'] = $idMap[$table][(string) $row['id']];
        }
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            $parent = $foreignKey['foreign_table'];
            if (count($foreignKey['columns']) !== 1 || $foreignKey['foreign_columns'][0] !== 'id') {
                continue;
            }
            $column = $foreignKey['columns'][0];
            if (! isset($row[$column]) || $row[$column] === null) {
                continue;
            }
            if (isset($tenantTables[$parent])) {
                if (! isset($idMap[$parent][(string) $row[$column]])) {
                    return null;
                }
                $row[$column] = $idMap[$parent][(string) $row[$column]];
            }
        }

        if (array_key_exists('company_id', $row)) {
            $row['company_id'] = $companyId;
        }

        if ($table === 'model_has_roles' || $table === 'model_has_permissions') {
            if (($row['model_type'] ?? null) !== (new User)->getMorphClass()) {
                return null;
            }
            $isRole = $table === 'model_has_roles';
            $sharedTable = $isRole ? 'roles' : 'permissions';
            $key = $isRole ? 'role_id' : 'permission_id';
            if (isset($row[$key])) {
                if (! isset($sharedIdMap[$sharedTable][(string) $row[$key]])) {
                    return null;
                }
                $row[$key] = $sharedIdMap[$sharedTable][(string) $row[$key]];
            }
            if (! isset($row['model_id'], $idMap['users'][(string) $row['model_id']])) {
                return null;
            }
            $row['model_id'] = $idMap['users'][(string) $row['model_id']];
            $teamKey = app(PermissionRegistrar::class)->teamsKey;
            if (array_key_exists($teamKey, $row)) {
                $row[$teamKey] = $companyId;
            }
        }

        foreach ($row as $column => $value) {
            if (is_string($value) && ($column === 'path' || str_ends_with($column, '_path'))) {
                if ($this->isOtherCompanyPath($value, $sourceCompanyId)) {
                    return null;
                }
                $row[$column] = $this->rewriteCompanyPath($value, $sourceCompanyId, $companyId);
            }
        }

        return $row;
    }

    /** Quien restaura sigue entrando con su correo y contraseña actuales, como administrador. */
    private function keepRestorer(array $me, int $companyId): User
    {
        $existing = DB::table('users')->where('email', $me['email'])->where('company_id', $companyId)->first();
        if ($existing) {
            DB::table('users')->where('id', $existing->id)->update([
                'password' => $me['password'],
                'active' => 1,
                'company_id' => $companyId,
            ]);
            $user = User::query()->findOrFail($existing->id);
        } else {
            $columns = array_flip(app(BackupExporter::class)->columns('users'));
            $row = array_intersect_key($me, $columns);
            unset($row['id']);
            $row['company_id'] = $companyId;
            $user = User::query()->findOrFail(DB::table('users')->insertGetId($row));
        }
        $user->forgetCachedPermissions();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Teams::forUserIn($user, $companyId, fn (User $u) => $u->hasRole('Administrador') ? null : $u->assignRole('Administrador'));

        return $user;
    }

    private function collectPaths(string $table, array $row, array &$localFiles, array &$publicFiles): void
    {
        foreach ($row as $column => $value) {
            if (! is_string($value) || $value === '') {
                continue;
            }
            if ($table === 'companies' && $column === 'logo_path') {
                $publicFiles[$value] = true;
            } elseif ($column === 'path' || str_ends_with($column, '_path')) {
                $localFiles[$value] = true;
            }
        }
    }

    private function restoreFiles(
        ZipArchive $zip,
        array $manifest,
        SecretCodec $codec,
        int $sourceCompanyId,
        int $companyId,
        array $oldLocalFiles,
        array $oldPublicFiles,
    ): int {
        $disk = Storage::disk(config('backup.disk'));
        foreach ([
            "attachments/$companyId/",
            "dian/xml/$companyId/",
            "dian/nomina/$companyId/",
            "dian/recibidos/$companyId/",
            "dian/certificados/$companyId/",
        ] as $prefix) {
            foreach ($disk->allFiles(dirname($prefix)) as $path) {
                if (str_starts_with($path, $prefix)) {
                    $oldLocalFiles[$path] = true;
                }
            }
        }
        foreach (array_keys($oldLocalFiles) as $path) {
            $this->assertSafePath($path);
            $disk->delete($path);
        }
        foreach (array_keys($oldPublicFiles) as $path) {
            $this->assertSafePath($path);
            Storage::disk('public')->delete($path);
        }

        $count = 0;
        foreach ($manifest['files'] ?? [] as $file) {
            $sourcePath = (string) ($file['path'] ?? '');
            $this->assertSafePath($sourcePath);
            if ($this->isOtherCompanyPath($sourcePath, $sourceCompanyId)) {
                continue;
            }
            $path = $this->rewriteCompanyPath($sourcePath, $sourceCompanyId, $companyId);
            $contents = $zip->getFromName('files/'.$sourcePath);
            if ($contents === false) {
                throw new RuntimeException("Al respaldo le falta el archivo $sourcePath.");
            }
            if (! $disk->put($path, ! empty($file['encrypted']) ? $codec->seal($contents) : $contents)) {
                throw new RuntimeException("No se pudo restaurar el archivo $path.");
            }
            $count++;
        }

        $sourceLogo = $this->sourceCompanyFromZip($zip, $sourceCompanyId)['logo_path'] ?? null;
        foreach ($manifest['public'] ?? [] as $sourcePath) {
            $sourcePath = (string) $sourcePath;
            if ($sourcePath !== $sourceLogo) {
                continue;
            }
            $this->assertSafePath($sourcePath);
            $contents = $zip->getFromName('public/'.$sourcePath);
            if ($contents === false) {
                throw new RuntimeException("Al respaldo le falta el archivo público $sourcePath.");
            }
            $target = 'companies/'.$companyId.'/'.basename($sourcePath);
            if (! Storage::disk('public')->put($target, $contents)) {
                throw new RuntimeException("No se pudo restaurar el archivo público $target.");
            }
            DB::table('companies')->where('id', $companyId)->update(['logo_path' => $target]);
        }

        return $count;
    }

    private function rewriteCompanyPath(string $path, int $sourceCompanyId, int $companyId): string
    {
        $this->assertSafePath($path);
        $namespaces = ['attachments', 'dian/xml', 'dian/nomina', 'dian/recibidos', 'dian/certificados'];
        foreach ($namespaces as $namespace) {
            $prefix = "$namespace/$sourceCompanyId/";
            if (str_starts_with($path, $prefix)) {
                return "$namespace/$companyId/".substr($path, strlen($prefix));
            }
        }

        return $path;
    }

    private function isOtherCompanyPath(string $path, int $sourceCompanyId): bool
    {
        foreach (['attachments', 'dian/xml', 'dian/nomina', 'dian/recibidos', 'dian/certificados'] as $namespace) {
            if (preg_match('#^'.preg_quote($namespace, '#').'/(\d+)/#', $path, $matches)
                && (int) $matches[1] !== $sourceCompanyId) {
                return true;
            }
        }

        return false;
    }

    private function sourceCompanyFromZip(ZipArchive $zip, int $sourceCompanyId): array
    {
        $stream = $zip->getStream('data/companies.jsonl');
        if ($stream === false) {
            throw new RuntimeException('El respaldo no contiene la tabla de empresas.');
        }
        try {
            while (($line = fgets($stream)) !== false) {
                $row = json_decode($line, true);
                if (! is_array($row)) {
                    throw new RuntimeException('Los datos de empresas del respaldo están dañados.');
                }
                if ((int) ($row['id'] ?? 0) === $sourceCompanyId) {
                    return $row;
                }
            }
        } finally {
            fclose($stream);
        }

        throw new RuntimeException('No se encontró la empresa seleccionada dentro del respaldo.');
    }

    private function assertSafePath(string $path): void
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\') || in_array('..', explode('/', $path), true)) {
            throw new RuntimeException('El respaldo contiene una ruta de archivo no válida.');
        }
    }

    private function rowKey(string $table, array $row): string
    {
        if (isset($row['id'])) {
            return 'id:'.(string) $row['id'];
        }

        ksort($row);

        return 'row:'.hash('sha256', json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function open(string $zipPath, string $zipword): ZipArchive
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('El archivo no es un ZIP válido.');
        }
        $zip->setPassword($zipword);

        return $zip;
    }

    private function normalizeNit(?string $nit): string
    {
        return preg_replace('/\D+/', '', (string) $nit) ?? '';
    }

    private function sourceCompanyByNit(string $zipPath, string $password, string $targetNit): array
    {
        $zip = $this->open($zipPath, $password);
        try {
            $stream = $zip->getStream('data/companies.jsonl');
            if ($stream === false) {
                throw new RuntimeException('El respaldo no contiene la tabla de empresas.');
            }
            $matches = [];
            try {
                while (($line = fgets($stream)) !== false) {
                    if (trim($line) === '') {
                        continue;
                    }
                    $row = json_decode($line, true);
                    if (! is_array($row)) {
                        throw new RuntimeException('Los datos de empresas del respaldo están dañados.');
                    }
                    if ($this->normalizeNit($row['nit'] ?? null) === $targetNit) {
                        $matches[] = $row;
                    }
                }
            } finally {
                fclose($stream);
            }
            if ($matches === []) {
                throw new RuntimeException('No se encontró en el respaldo una empresa con el mismo NIT.');
            }
            if (count($matches) > 1) {
                throw new RuntimeException('El respaldo contiene varias empresas con el mismo NIT; no se puede determinar cuál restaurar.');
            }
            if (empty($matches[0]['id'])) {
                throw new RuntimeException('No se pudo determinar la empresa de origen del respaldo.');
            }

            return $matches[0];
        } finally {
            $zip->close();
        }
    }
}
