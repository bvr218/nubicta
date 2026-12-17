<?php

namespace Tests\Unit;

use App\Http\Controllers\Settings\BackupController;
use App\Http\Controllers\Settings\CompanyBackupController;
use App\Http\Middleware\CompanyLogoutAfterRestore;
use App\Http\Middleware\LogoutAfterRestore;
use App\Models\Company;
use App\Services\Backup\BackupExporter;
use App\Services\Backup\BackupImporter;
use App\Services\Backup\CompanyBackupExporter;
use App\Services\Backup\CompanyBackupImporter;
use App\Services\Backup\CompanyBackupScope;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use ZipArchive;

class CompanyBackupImporterCompatibilityTest extends TestCase
{
    private string $backupPassword;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backupPassword = bin2hex(random_bytes(16));
    }

    public function test_it_scopes_single_company_backups_to_the_matching_nit(): void
    {
        $zipPath = $this->backupZip([['id' => 17, 'nit' => '900123456']]);

        try {
            $manifest = app(CompanyBackupImporter::class)->inspectForCompany($zipPath, $this->backupPassword, new Company(['nit' => '900123456']));

            $this->assertSame('company', $manifest['_restore_scope']);
            $this->assertSame(17, $manifest['_source_company_id']);
        } finally {
            unlink($zipPath);
        }
    }

    public function test_it_selects_the_matching_company_from_a_multi_company_backup(): void
    {
        $zipPath = $this->backupZip([
            ['id' => 17, 'nit' => '900123456'],
            ['id' => 25, 'nit' => '800123456'],
        ]);

        try {
            $manifest = app(CompanyBackupImporter::class)->inspectForCompany($zipPath, $this->backupPassword, new Company(['nit' => '800-123-456']));

            $this->assertSame('company', $manifest['_restore_scope']);
            $this->assertSame(25, $manifest['_source_company_id']);
            $this->assertSame('800123456', $manifest['company']['nit']);
        } finally {
            unlink($zipPath);
        }
    }

    public function test_it_restores_only_the_matching_company_even_when_manifest_scope_is_global(): void
    {
        $zipPath = $this->backupZip([
            ['id' => 17, 'nit' => '900123456'],
            ['id' => 25, 'nit' => '800123456'],
        ], false, [], [], true);

        try {
            $manifest = app(CompanyBackupImporter::class)->inspectForCompany($zipPath, $this->backupPassword, new Company(['nit' => '900123456']));

            $this->assertSame('company', $manifest['_restore_scope']);
            $this->assertSame(17, $manifest['_source_company_id']);
        } finally {
            unlink($zipPath);
        }
    }

    public function test_it_rejects_a_backup_without_a_matching_company_nit(): void
    {
        $zipPath = $this->backupZip([['id' => 17, 'nit' => '900123456']]);

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('No se encontró en el respaldo una empresa con el mismo NIT.');
            app(CompanyBackupImporter::class)->inspectForCompany($zipPath, $this->backupPassword, new Company(['nit' => '800123456']));
        } finally {
            unlink($zipPath);
        }
    }

    public function test_it_classifies_legacy_backups_with_cross_company_audit_rows_as_company_scoped(): void
    {
        $zipPath = $this->backupZip(
            [['id' => 17, 'nit' => '900123456']],
            false,
            ['data/audit_logs.jsonl' => "{\"id\":1,\"company_id\":17}\n{\"id\":2,\"company_id\":25}\n"],
            ['audit_logs' => ['rows' => 2, 'columns' => ['id', 'company_id']]],
        );

        try {
            $manifest = app(CompanyBackupImporter::class)->inspectForCompany($zipPath, $this->backupPassword, new Company(['nit' => '900123456']));

            $this->assertSame('company', $manifest['_restore_scope']);
        } finally {
            unlink($zipPath);
        }
    }

    public function test_original_importer_accepts_a_new_single_company_manifest(): void
    {
        $zipPath = $this->backupZip([['id' => 17, 'nit' => '900123456']], true);

        try {
            $manifest = (new BackupImporter)->inspect($zipPath, $this->backupPassword);

            $this->assertSame(1, $manifest['format']);
            $this->assertSame('company', $manifest['scope']);
        } finally {
            unlink($zipPath);
        }
    }

    public function test_original_backup_services_are_replaced_by_compatible_subclasses(): void
    {
        $this->assertInstanceOf(CompanyBackupExporter::class, app(BackupExporter::class));
        $this->assertInstanceOf(CompanyBackupImporter::class, app(BackupImporter::class));
        $this->assertInstanceOf(CompanyBackupController::class, app(BackupController::class));
        $this->assertInstanceOf(CompanyLogoutAfterRestore::class, app(LogoutAfterRestore::class));
    }

    public function test_it_maps_shared_roles_from_legacy_global_backup_tables(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
        });
        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
        });
        DB::table('roles')->insert(['id' => 80, 'name' => 'Administrador', 'guard_name' => 'web']);

        $zipPath = $this->backupZip([['id' => 17, 'nit' => '900123456']], false, [
            'data/roles.jsonl' => json_encode(['id' => 5, 'name' => 'Administrador', 'guard_name' => 'web'], JSON_THROW_ON_ERROR)."\n",
        ]);
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($zipPath) === true);
            $zip->setPassword($this->backupPassword);
            $method = new \ReflectionMethod(CompanyBackupImporter::class, 'sharedIdMap');
            $map = $method->invoke(app(CompanyBackupImporter::class), [
                'shared' => [],
                'tables' => ['roles' => ['rows' => 1]],
            ], $zip);
            $zip->close();

            $this->assertSame(80, $map['roles']['5']);
        } finally {
            unlink($zipPath);
            Schema::dropIfExists('permissions');
            Schema::dropIfExists('roles');
        }
    }

    public function test_it_maps_shared_roles_to_the_target_company_copy(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->unsignedBigInteger('team_id')->nullable();
        });
        DB::table('roles')->insert([
            ['id' => 80, 'name' => 'Administrador', 'guard_name' => 'web', 'team_id' => null],
            ['id' => 81, 'name' => 'Administrador', 'guard_name' => 'web', 'team_id' => 6],
            ['id' => 82, 'name' => 'Administrador', 'guard_name' => 'web', 'team_id' => 7],
        ]);

        $zipPath = $this->backupZip([['id' => 17, 'nit' => '900123456']]);
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($zipPath) === true);
            $zip->setPassword($this->backupPassword);
            $method = new \ReflectionMethod(CompanyBackupImporter::class, 'sharedIdMap');
            $map = $method->invoke(app(CompanyBackupImporter::class), [
                'shared' => ['roles' => ['5' => ['name' => 'Administrador', 'guard_name' => 'web']]],
                'tables' => [],
            ], $zip, 6);
            $zip->close();

            $this->assertSame(81, $map['roles']['5']);
        } finally {
            unlink($zipPath);
            Schema::dropIfExists('roles');
        }
    }

    public function test_it_builds_id_map_from_non_seekable_zip_streams(): void
    {
        Schema::create('tenant_test_rows', function (Blueprint $table) {
            $table->id();
        });
        DB::table('tenant_test_rows')->insert([['id' => 1], ['id' => 5]]);

        $zipPath = $this->backupZip([['id' => 17, 'nit' => '900123456']], false, [
            'data/tenant_test_rows.jsonl' => "{\"id\":1}\n{\"id\":2}\n",
        ]);
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($zipPath) === true);
            $zip->setPassword($this->backupPassword);
            $method = new \ReflectionMethod(CompanyBackupImporter::class, 'buildIdMap');
            $map = $method->invoke(app(CompanyBackupImporter::class), $zip, [
                'tenant_test_rows' => ['rows' => 2],
            ], ['tenant_test_rows' => ['id:1' => true, 'id:2' => true]], 1, 17);
            $zip->close();

            $this->assertSame(6, $map['tenant_test_rows']['1']);
            $this->assertSame('2', $map['tenant_test_rows']['2']);
        } finally {
            unlink($zipPath);
            Schema::dropIfExists('tenant_test_rows');
        }
    }

    public function test_it_ignores_foreign_company_and_orphan_rows_in_a_single_company_backup(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('nit')->nullable();
        });
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
        });
        Schema::create('audit_log_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('audit_log_id')->constrained('audit_logs');
        });

        $entries = [
            'data/audit_logs.jsonl' => "{\"id\":1,\"company_id\":17}\n{\"id\":2,\"company_id\":25}\n",
            'data/audit_log_details.jsonl' => "{\"id\":11,\"audit_log_id\":1}\n{\"id\":22,\"audit_log_id\":2}\n{\"id\":33,\"audit_log_id\":999}\n",
        ];
        $zipPath = $this->backupZip(
            [['id' => 17, 'nit' => '900123456']],
            false,
            $entries,
            [
                'audit_logs' => ['rows' => 2, 'columns' => ['id', 'company_id']],
                'audit_log_details' => ['rows' => 3, 'columns' => ['id', 'audit_log_id']],
            ],
        );

        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($zipPath) === true);
            $zip->setPassword($this->backupPassword);
            $scope = new CompanyBackupScope(['companies', 'audit_logs', 'audit_log_details']);
            $tenantTables = $scope->tenantTables();
            $tableData = array_intersect_key([
                'companies' => ['columns' => ['id', 'nit']],
                'audit_logs' => ['columns' => ['id', 'company_id']],
                'audit_log_details' => ['columns' => ['id', 'audit_log_id']],
            ], $tenantTables);
            $method = new \ReflectionMethod(CompanyBackupImporter::class, 'assertCompanyScope');
            $allowed = $method->invoke(app(CompanyBackupImporter::class), $zip, $tableData, $scope, $tenantTables, 17);
            $zip->close();

            $this->assertSame(['id:1'], array_keys($allowed['audit_logs']));
            $this->assertSame(['id:11'], array_keys($allowed['audit_log_details']));
        } finally {
            unlink($zipPath);
            Schema::dropIfExists('audit_log_details');
            Schema::dropIfExists('audit_logs');
            Schema::dropIfExists('companies');
        }
    }

    /** @param list<array{id:int,nit:string}> $companies */
    private function backupZip(
        array $companies,
        bool $companyScoped = false,
        array $extraEntries = [],
        array $extraTables = [],
        bool $globalScoped = false,
    ): string {
        $path = tempnam(sys_get_temp_dir(), 'backup-compat-');
        $zip = new ZipArchive;
        $this->assertSame(true, $zip->open($path, ZipArchive::OVERWRITE));
        $manifest = [
            'app' => 'nubicta',
            'format' => 1,
            'company' => ['name' => 'Empresa de prueba', 'nit' => $companies[0]['nit']],
            'tables' => ['companies' => ['rows' => count($companies), 'columns' => ['id', 'nit']], ...$extraTables],
        ];
        if ($companyScoped) {
            $manifest['scope'] = 'company';
        }
        if ($globalScoped) {
            $manifest['scope'] = 'global';
        }
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $zip->addFromString('data/companies.jsonl', implode("\n", array_map(
            fn (array $company) => json_encode($company, JSON_THROW_ON_ERROR),
            $companies,
        ))."\n");
        foreach ($extraEntries as $entry => $contents) {
            $zip->addFromString($entry, $contents);
        }
        foreach (['manifest.json', 'data/companies.jsonl', ...array_keys($extraEntries)] as $entry) {
            $this->assertTrue($zip->setEncryptionName($entry, ZipArchive::EM_AES_256, $this->backupPassword));
        }
        $this->assertTrue($zip->close());

        return $path;
    }
}
