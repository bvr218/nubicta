<?php

namespace App\Services\Backup;

use App\Models\Backup;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/** Genera el ZIP de respaldo (datos en JSON por tabla + archivos), cifrado con AES-256 y la contraseña elegida. */
class CompanyBackupExporter extends BackupExporter
{
    public function exportForCompany(Backup $backup, string $password, int $companyId): void
    {
        $belongsToCompany = $backup->company_id !== null
            ? (int) $backup->company_id === $companyId
            : DB::table('users')->where('id', $backup->user_id)->where('company_id', $companyId)->exists();
        if (! $belongsToCompany) {
            throw new RuntimeException('El respaldo no pertenece a la empresa solicitada.');
        }

        $codec = SecretCodec::current();
        $company = DB::table('companies')->where('id', $companyId)->first(['id', 'business_name', 'nit']);
        if (! $company) {
            throw new RuntimeException('No se encontró la empresa del respaldo.');
        }
        $disk = Storage::disk(config('backup.disk'));
        $tables = $this->tables();
        $scope = new CompanyBackupScope($tables);
        $tenantTables = $scope->tenantTables();
        $tmp = storage_path('app/tmp/backup-'.$backup->id.'-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($tmp.'/data');
        $relative = 'backups/nubicta-respaldo-'.now()->format('Ymd-His').'-'.$backup->id.'.zip';
        $zipPath = $disk->path($relative);
        File::ensureDirectoryExists(dirname($zipPath));

        try {
            $zip = new ZipArchive;
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('No se pudo crear el archivo de respaldo.');
            }
            $add = function (string $name, ?string $source = null, ?string $contents = null) use ($zip, $password) {
                $source !== null ? $zip->addFile($source, $name) : $zip->addFromString($name, $contents);
                $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password);
            };

            $tableData = [];
            $localPaths = [];
            $publicPaths = [];
            $sharedReferences = ['roles' => [], 'permissions' => []];
            foreach ($tenantTables as $table => $tableScope) {
                $file = "$tmp/data/$table.jsonl";
                $query = $scope->query($table, $companyId);
                $tableData[$table] = [
                    'scope' => $tableScope,
                    'rows' => $this->dumpTable($table, $file, $codec, $query, $localPaths, $publicPaths, $sharedReferences),
                    'columns' => $this->columns($table),
                ];
                $add("data/$table.jsonl", $file);
            }

            $files = [];
            $companyDirectories = [
                "attachments/$companyId/",
                "dian/xml/$companyId/",
                "dian/nomina/$companyId/",
                "dian/recibidos/$companyId/",
            ];
            $availableLocalPaths = array_fill_keys(array_keys($localPaths), true);
            foreach ($disk->allFiles() as $path) {
                if (collect($companyDirectories)->contains(fn ($prefix) => str_starts_with($path, $prefix))) {
                    $availableLocalPaths[$path] = true;
                }
            }
            foreach (array_keys($availableLocalPaths) as $path) {
                if ($this->skipped($path)) {
                    continue;
                }
                $this->assertSafePath($path);
                $this->assertCompanyPath($path, $companyId);
                if (! $disk->exists($path)) {
                    throw new RuntimeException("Falta un archivo de la empresa requerido por el respaldo: $path.");
                }
                $contents = $disk->get($path);
                $encrypted = strlen($contents) < 20_000_000 && str_starts_with($contents, 'eyJpdiI6') && SecretCodec::isPayload(trim($contents));
                if ($encrypted) {
                    try {
                        $contents = $codec->open(trim($contents));
                    } catch (\Throwable) {
                        $encrypted = false;
                    }
                }
                $add("files/$path", null, $contents);
                $files[] = ['path' => $path, 'encrypted' => $encrypted];
            }

            $public = [];
            foreach (array_keys($publicPaths) as $path) {
                $this->assertSafePath($path);
                if (Storage::disk('public')->exists($path)) {
                    $add('public/'.$path, Storage::disk('public')->path($path));
                    $public[] = $path;
                } else {
                    throw new RuntimeException("Falta el logo de la empresa requerido por el respaldo: $path.");
                }
            }

            foreach ($sharedReferences['roles'] as $id => $role) {
                $sharedReferences['roles'][$id] = DB::table('roles')->where('id', $id)->first(['name', 'guard_name']);
            }
            foreach ($sharedReferences['permissions'] as $id => $permission) {
                $sharedReferences['permissions'][$id] = DB::table('permissions')->where('id', $id)->first(['name', 'guard_name']);
            }
            $manifest = [
                'app' => 'nubicta', 'format' => config('backup.format'), 'edition' => config('backup.edition'), 'scope' => 'company', 'created_at' => now()->toIso8601String(),
                'company' => ['id' => $company->id, 'name' => $company->business_name, 'nit' => $company->nit],
                'shared' => $sharedReferences,
                'migrations' => DB::table('migrations')->orderBy('id')->pluck('migration'),
                'tables' => $tableData, 'files' => $files, 'public' => $public,
            ];
            $add('manifest.json', null, json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $zip->addFromString('LEEME.txt', "Respaldo de Nubicta. Contiene únicamente la información de la empresa {$company->business_name}.\n"
                ."Los archivos están cifrados (AES-256) con la contraseña que elegiste al generarlo.\n"
                ."Para restaurarlo: Configuración > Copias de seguridad > Restaurar, en Nubicta nube o en Nubicta privado.\n");
            if (! $zip->close()) {
                throw new RuntimeException('No se pudo terminar el archivo de respaldo.');
            }

            $backup->update([
                'status' => 'listo', 'path' => $relative, 'size' => filesize($zipPath), 'finished_at' => now(),
                'summary' => ['tablas' => count($tableData), 'filas' => array_sum(array_column($tableData, 'rows')), 'archivos' => count($files)],
            ]);
        } catch (\Throwable $e) {
            @unlink($zipPath);
            throw $e;
        } finally {
            File::deleteDirectory($tmp);
        }
    }

    /** @return list<string> */
    public function tables(): array
    {
        $skip = config('backup.skip_tables');

        return collect(Schema::getTables())
            ->pluck('name')
            ->reject(fn ($t) => in_array($t, $skip, true) || str_starts_with($t, 'telescope_') || str_starts_with($t, 'pulse_'))
            ->values()->all();
    }

    /** @return list<string> */
    public function columns(string $table): array
    {
        return Schema::getColumnListing($table);
    }

    private function dumpTable(
        string $table,
        string $file,
        SecretCodec $codec,
        Builder $query,
        array &$localPaths,
        array &$publicPaths,
        array &$sharedReferences,
    ): int {
        $out = fopen($file, 'w');
        $n = 0;
        $write = function ($row) use ($out, $codec, &$n, $table, &$localPaths, &$publicPaths, &$sharedReferences) {
            $row = (array) $row;
            foreach ($row as $k => $v) {
                if (is_string($v)) {
                    if ($v !== '' && ($k === 'path' || str_ends_with($k, '_path'))) {
                        if ($table === 'companies' && $k === 'logo_path') {
                            $publicPaths[$v] = true;
                        } else {
                            $localPaths[$v] = true;
                        }
                    }
                    $row[$k] = $codec->open($v);
                }
            }
            if ($table === 'model_has_roles' && isset($row['role_id'])) {
                $sharedReferences['roles'][$row['role_id']] = null;
            }
            if ($table === 'model_has_permissions' && isset($row['permission_id'])) {
                $sharedReferences['permissions'][$row['permission_id']] = null;
            }
            fwrite($out, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
            $n++;
        };
        if (in_array('id', $this->columns($table), true)) {
            $query->orderBy('id')->chunkById(2000, fn ($rows) => $rows->each($write));
        } else {
            foreach ($query->cursor() as $row) {
                $write($row);
            }
        }
        fclose($out);

        return $n;
    }

    private function skipped(string $path): bool
    {
        foreach (config('backup.skip_dirs') as $dir) {
            if ($path === $dir || str_starts_with($path, $dir.'/')) {
                return true;
            }
        }

        return str_starts_with(basename($path), '.');
    }

    private function assertSafePath(string $path): void
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\') || in_array('..', explode('/', $path), true)) {
            throw new RuntimeException('El respaldo contiene una ruta de archivo no válida.');
        }
    }

    private function assertCompanyPath(string $path, int $companyId): void
    {
        foreach (['attachments', 'dian/xml', 'dian/nomina', 'dian/recibidos', 'dian/certificados'] as $namespace) {
            if (preg_match('#^'.preg_quote($namespace, '#').'/(\d+)/#', $path, $matches)
                && (int) $matches[1] !== $companyId) {
                throw new RuntimeException('La empresa tiene una ruta de archivo asignada a otra empresa.');
            }
        }
    }
}
