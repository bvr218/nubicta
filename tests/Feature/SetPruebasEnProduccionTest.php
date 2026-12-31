<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DianSetting;
use App\Models\DianTransmission;
use App\Services\Dian\CertificateService;
use App\Services\Dian\DianService;
use App\Support\CurrentCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/** El set de pruebas (p. ej. el del documento soporte) va a habilitación aunque la empresa ya facture en producción. */
class SetPruebasEnProduccionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        parent::tearDown();
    }

    public static function operaciones(): array
    {
        return [
            'envio del set' => ['SendTestSetAsync', 'habilitacion'],
            'estado del set' => ['GetStatusZip', 'habilitacion'],
            'factura real' => ['SendBillSync', 'produccion'],
        ];
    }

    #[DataProvider('operaciones')]
    public function test_cada_operacion_va_a_su_servidor(string $operation, string $environment): void
    {
        $company = Company::create(['nit' => '900123456', 'business_name' => 'Pruebas', 'municipality_code' => '11001', 'department_code' => '11']);
        CurrentCompany::set($company->id);
        $settings = DianSetting::current()->forceFill(['environment' => 'produccion', 'simulated' => false]);

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'Pruebas'], $key), null, $key, 1), $cert);
        openssl_pkey_export($key, $pkey);
        $this->mock(CertificateService::class)->shouldReceive('load')->andReturn(['cert' => $cert, 'pkey' => $pkey]);
        Http::fake(['*' => Http::response('<r/>', 200)]);

        (new ReflectionMethod(DianService::class, 'send'))->invoke(
            new DianService($settings, $company), $operation,
            ['fileName' => 'z1.zip', 'contentFile' => 'eA==', 'testSetId' => 'abc', 'trackId' => 'abc'],
            ['scope' => 'ds', 'document_kind' => 'DS', 'document_number' => 'SEDS984000001'],
        );

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === config("dian.endpoints.$environment"));
        $this->assertSame($environment, DianTransmission::withoutGlobalScopes()->sole()->environment);
    }
}
