<?php

namespace Tests\Unit;

use App\Http\Controllers\ApiV1\ApiPresenter;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\DocumentType;
use App\Models\SalesDocument;
use App\Services\Documents\DocumentLocator;
use App\Services\Documents\TradeRegistrar;
use App\Support\CurrentCompany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class QuotationTextsTest extends TestCase
{
    private bool $isolatedDatabase = false;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
        ]);
        DB::purge('sqlite');
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Quotation tests require an in-memory SQLite database.');
        }
        $this->isolatedDatabase = true;
        Schema::disableForeignKeyConstraints();
        (require database_path('migrations/2026_10_14_300001_create_sales_documents_tables.php'))->up();
        Schema::table('sales_documents', function (Blueprint $table) {
            $table->unsignedBigInteger('contact_person_id')->nullable();
            $table->unsignedBigInteger('price_list_id')->nullable();
            $table->string('external_reference')->nullable();
            $table->string('request_hash')->nullable();
            $table->string('payment_form')->nullable();
            $table->text('principal')->nullable();
            $table->text('external_invoice')->nullable();
        });
        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('identification')->nullable();
            $table->string('name')->nullable();
            $table->string('phone_indicative')->nullable();
            $table->string('phone')->nullable();
            $table->string('mobile')->nullable();
            $table->string('phone_extension')->nullable();
            $table->string('municipality_code')->nullable();
        });
        Schema::create('municipalities', function (Blueprint $table) {
            $table->string('code');
            $table->string('name');
        });
        Schema::create('document_types', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->string('unit_label')->nullable();
        });
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
        });
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
        });
        Schema::create('sales_document_retentions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sales_document_id');
            $table->unsignedBigInteger('tax_id')->nullable();
            $table->string('type')->nullable();
            $table->string('name')->nullable();
            $table->decimal('value')->default(0);
        });
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('auditable_type');
            $table->unsignedBigInteger('auditable_id');
            $table->string('event');
            $table->text('new_values')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        DB::table('contacts')->insert(['id' => 1, 'company_id' => 1, 'identification' => '123', 'name' => 'Cliente']);
        DB::table('document_types')->insert(['id' => 1, 'code' => '1']);
        CurrentCompany::set(1);
        AuditLog::$enabled = false;
    }

    protected function tearDown(): void
    {
        AuditLog::$enabled = true;
        CurrentCompany::set(null);
        if ($this->isolatedDatabase) {
            foreach (['audit_logs', 'sales_document_retentions', 'warehouses', 'accounts', 'products', 'document_types', 'municipalities', 'contacts', 'sales_document_payments', 'sales_document_item_taxes', 'sales_document_items', 'sales_documents'] as $table) {
                Schema::dropIfExists($table);
            }
            Schema::enableForeignKeyConstraints();
        }
        parent::tearDown();
    }

    private function createQuote(array $data): SalesDocument
    {
        $type = new DocumentType(['id' => 1, 'prefix' => 'C', 'electronic_type' => 'NoElectronic']);
        $type->id = 1;
        $contact = new Contact;
        $contact->id = 1;
        $calc = ['subtotal' => 0, 'discount' => 0, 'tax_total' => 0, 'withholding_total' => 0, 'total' => 0];

        return (new \ReflectionMethod(TradeRegistrar::class, 'createSale'))->invoke(
            app(TradeRegistrar::class), 'CT', $type, 1, 'CT-1-1', $contact, $calc, null,
            ['date' => '2026-01-01', ...$data], 0, '2026-01-01'
        );
    }

    public function test_new_texts_are_preserved_for_editing_without_duplicating_observations(): void
    {
        $doc = $this->createQuote(['header_text' => "Encabezado\nsaludo", 'footer_text' => "Condiciones\npago"]);
        $this->assertSame("Encabezado\nsaludo|Condiciones\npago", $doc->observations);
        $this->assertSame("Encabezado\nsaludo\nCondiciones\npago", $doc->quotationObservations());
        $this->assertSame("Encabezado\nsaludo\nCondiciones\npago", ApiPresenter::sale($doc->fresh())['observaciones']);
        $payload = DocumentLocator::payload($doc->fresh());
        $this->assertSame("Encabezado\nsaludo", $payload['header_text']);
        $this->assertSame("Condiciones\npago", $payload['footer_text']);
        $this->assertSame('', $payload['observations']);
        $this->assertFalse($payload['quote_legacy_text']);
    }

    public function test_old_text_is_loaded_whole_and_api_observations_are_not_lost(): void
    {
        $legacy = $this->createQuote([]);
        $legacy->update(['observations' => "Texto antiguo\nsin separador"]);
        $payload = DocumentLocator::payload($legacy->fresh());
        $this->assertSame('', $payload['header_text']);
        $this->assertSame("Texto antiguo\nsin separador", $payload['footer_text']);
        $this->assertSame('', $payload['observations']);
        $this->assertTrue($payload['quote_legacy_text']);
        $this->assertSame("Texto antiguo\nsin separador", ApiPresenter::sale($legacy->fresh())['observaciones']);

        $legacy->delete();
        $new = $this->createQuote(['header_text' => 'Saludo', 'observations' => 'Nota', 'footer_text' => 'Pago']);
        $this->assertSame('Saludo', $new->quotationTexts()['header_text']);
        $this->assertSame("Nota\nPago", $new->quotationTexts()['footer_text']);
        $this->assertSame("Saludo|Nota\nPago", $new->observations);
    }

    public function test_separator_is_reserved_even_when_header_is_empty(): void
    {
        $doc = $this->createQuote(['header_text' => '', 'footer_text' => 'Pago | contado']);
        $this->assertSame('|Pago ｜ contado', $doc->observations);
        $payload = DocumentLocator::payload($doc->fresh());
        $this->assertSame('', $payload['header_text']);
        $this->assertSame('Pago ｜ contado', $payload['footer_text']);
        $this->assertFalse($payload['quote_legacy_text']);

        $doc->delete();
        $doc = $this->createQuote(['header_text' => 'Hola | cliente', 'observations' => 'Nota | extra', 'footer_text' => 'Pago | contado']);
        $this->assertSame("Hola ｜ cliente|Nota ｜ extra\nPago ｜ contado", $doc->observations);
        $this->assertSame('Hola ｜ cliente', $doc->quotationTexts()['header_text']);
        $this->assertSame("Nota ｜ extra\nPago ｜ contado", $doc->quotationTexts()['footer_text']);

        $doc->delete();
        $doc = $this->createQuote([]);
        $this->assertSame('|', $doc->observations);
        $this->assertNull($doc->quotationObservations());
    }

    public function test_quote_line_rates_and_discount_are_exposed(): void
    {
        $doc = $this->createQuote(['header_text' => '', 'footer_text' => '']);
        DB::table('sales_document_items')->insert([
            'id' => 1, 'sales_document_id' => $doc->id, 'position' => 1, 'description' => 'Servicio',
            'quantity' => 2, 'price' => 100, 'discount' => 10, 'subtotal' => 190, 'tax_total' => 36.1, 'total' => 226.1,
        ]);
        DB::table('sales_document_item_taxes')->insert([
            ['sales_document_item_id' => 1, 'name' => 'IVA', 'type' => 'IVA', 'percentage' => 19, 'value' => 36.1],
            ['sales_document_item_id' => 1, 'name' => 'ReteICA', 'type' => 'ReteICA', 'percentage' => 6, 'value' => 1.14],
        ]);
        $detail = (new \ReflectionMethod(DocumentLocator::class, 'trade'))->invoke(null, $doc);
        $line = $detail['items']->first();
        $this->assertSame(100.0, $line['price']);
        $this->assertSame(5.0, $line['discount_percent']);
        $this->assertSame(19.0, $line['charge_rate']);
        $this->assertEqualsWithDelta(0.6, $line['withholding_percent'], 0.000001);
    }
}
