<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\Backup\CompanyBackupScope;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CompanyBackupScopeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->boolean('is_superadmin')->default(false);
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
        });
        Schema::create('tenant_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
        });
        Schema::create('tenant_record_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('record_id')->constrained('tenant_records');
        });
        Schema::create('record_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('record_id')->constrained('tenant_records');
        });
        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('model_id');
            $table->string('model_type');
            $table->foreign('role_id')->references('id')->on('roles');
        });

        DB::table('companies')->insert([['id' => 1], ['id' => 2]]);
        DB::table('users')->insert([
            ['id' => 10, 'company_id' => 1, 'is_superadmin' => false],
            ['id' => 20, 'company_id' => 2, 'is_superadmin' => false],
            ['id' => 30, 'company_id' => 1, 'is_superadmin' => true],
        ]);
        DB::table('roles')->insert(['id' => 1]);
        DB::table('tenant_records')->insert([['id' => 101, 'company_id' => 1], ['id' => 202, 'company_id' => 2]]);
        DB::table('tenant_record_links')->insert([
            ['id' => 1, 'company_id' => 1, 'record_id' => 101],
            ['id' => 2, 'company_id' => 2, 'record_id' => 101],
        ]);
        DB::table('record_lines')->insert([['id' => 11, 'record_id' => 101], ['id' => 22, 'record_id' => 202]]);
        DB::table('model_has_roles')->insert([
            ['team_id' => 1, 'role_id' => 1, 'model_id' => 10, 'model_type' => (new User)->getMorphClass()],
            ['team_id' => 1, 'role_id' => 1, 'model_id' => 30, 'model_type' => (new User)->getMorphClass()],
            ['team_id' => 2, 'role_id' => 1, 'model_id' => 10, 'model_type' => (new User)->getMorphClass()],
            ['team_id' => 2, 'role_id' => 1, 'model_id' => 20, 'model_type' => (new User)->getMorphClass()],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['model_has_roles', 'record_lines', 'tenant_record_links', 'tenant_records', 'roles', 'users', 'companies'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_it_scopes_direct_related_and_user_permission_rows_to_one_company(): void
    {
        $tables = ['companies', 'users', 'roles', 'tenant_records', 'tenant_record_links', 'record_lines', 'model_has_roles'];
        $scope = new CompanyBackupScope($tables);

        $this->assertSame(
            ['company', 'company', 'company', 'company', 'related', 'pivot'],
            array_values($scope->tenantTables()),
        );
        $this->assertSame([101], $scope->query('tenant_records', 1)->orderBy('id')->pluck('id')->all());
        $this->assertSame([1], $scope->query('tenant_record_links', 1)->orderBy('id')->pluck('id')->all());
        $this->assertSame([11], $scope->query('record_lines', 1)->orderBy('id')->pluck('id')->all());
        $this->assertSame([10], $scope->query('users', 1)->orderBy('id')->pluck('id')->all());
        $this->assertSame([10], $scope->query('model_has_roles', 1)->orderBy('model_id')->pluck('model_id')->all());
        $this->assertSame([1], $scope->query('model_has_roles', 1)->pluck('team_id')->all());
        $this->assertSame([], $scope->query('roles', 1)->pluck('id')->all());
    }
}
