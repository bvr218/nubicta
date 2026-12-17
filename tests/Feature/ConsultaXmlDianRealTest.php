<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DianSetting;
use App\Services\Dian\CertificateService;
use App\Services\Dian\DianService;
use App\Support\CurrentCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * JFM: traer el XML de una factura recibida (GetXmlByDocumentKey) solo lee; los documentos reales están en
 * producción. Una empresa aún en habilitación o en modo simulado igual debe consultarlos en la DIAN real.
 */
class ConsultaXmlDianRealTest extends TestCase
{
    use RefreshDatabase;

    private function service(bool $simulated, string $environment, bool $withCertificate = true): DianService
    {
        $company = Company::create(['nit' => '1110487437', 'business_name' => 'Pruebas XML', 'municipality_code' => '73001', 'department_code' => '73']);
        CurrentCompany::set($company->id);
        $settings = DianSetting::current()->forceFill(['environment' => $environment, 'simulated' => $simulated]);
        $settings->save();
        if ($withCertificate) {
            $svc = app(CertificateService::class);
            $svc->store($settings, $svc->makeTestCertificate($company, 'clave'), 'clave', 'prueba.p12', $company);
        }

        return new DianService($settings->fresh(), $company);
    }

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        parent::tearDown();
    }

    public function test_simulada_en_habilitacion_consulta_el_xml_en_produccion(): void
    {
        $xml = '<Invoice>ok</Invoice>';
        Http::fake(['*' => Http::response('<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope" xmlns:b="http://schemas.datacontract.org/2004/07/EventResponse"><s:Body><b:Code>100</b:Code><b:XmlBytesBase64>'.base64_encode($xml).'</b:XmlBytesBase64></s:Body></s:Envelope>')]);

        $this->assertSame($xml, $this->service(true, 'habilitacion')->xmlByDocumentKey(str_repeat('a', 96)));
        Http::assertSent(fn (Request $r) => $r->url() === config('dian.endpoints.produccion'));
    }

    public function test_sin_certificado_sigue_simulada(): void
    {
        Http::fake();

        $this->expectExceptionMessage('No se encontró documento');
        try {
            $this->service(true, 'habilitacion', false)->xmlByDocumentKey(str_repeat('b', 96));
        } finally {
            Http::assertNothingSent();
        }
    }
}
