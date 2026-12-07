<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class CompanyLogoTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        DB::table('departments')->insertOrIgnore(['code' => '73', 'name' => 'Tolima']);
        DB::table('municipalities')->insertOrIgnore(['code' => '73001', 'department_code' => '73', 'name' => 'Ibagué']);
        $this->company = Company::create([
            'nit' => '900000001', 'business_name' => 'Empresa Prueba SAS', 'department_code' => '73',
            'municipality_code' => '73001', 'logo_path' => 'logos/anterior.png',
        ]);
        $this->user = User::factory()->create(['company_id' => $this->company->id, 'active' => true]);
        $this->user->assignRole('Administrador');
    }

    private function payload(): array
    {
        return [
            'person_type' => 'juridica', 'identification_type' => '31', 'nit' => '900000001',
            'business_name' => 'Empresa Prueba SAS', 'tax_regime' => '48', 'address' => 'Calle 1',
            'department_code' => '73', 'municipality_code' => '73001', 'phone' => '1234567',
            'email' => 'empresa@example.test', 'logo' => UploadedFile::fake()->image('logo.png'),
        ];
    }

    public function test_logo_is_saved_on_the_public_disk(): void
    {
        Storage::fake('public');
        $this->actingAs($this->user)->post('/configuracion/empresa', $this->payload())->assertSessionHasNoErrors();

        $path = $this->company->fresh()->logo_path;
        $this->assertStringStartsWith('logos/', $path);
        Storage::disk('public')->assertExists($path);
    }

    public function test_failed_upload_preserves_the_previous_logo_and_reports_an_error(): void
    {
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->once()->andReturn(false);
        Storage::set('public', $disk);
        $this->actingAs($this->user)->post('/configuracion/empresa', $this->payload())->assertSessionHasErrors('logo');

        $this->assertSame('logos/anterior.png', $this->company->fresh()->logo_path);
    }
}
