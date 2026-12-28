<?php

namespace Tests\Unit;

use App\Models\DianInboxDocument;
use App\Models\AuditLog;
use App\Models\DocumentType;
use App\Http\Controllers\DocumentFormController;
use App\Services\Accounting\AccountResolver;
use App\Services\Documents\Numbering;
use App\Services\Documents\TradeRegistrar;
use App\Services\Inventory\InventoryService;
use App\Services\Purchases\InvoiceProductMatcher;
use App\Services\Purchases\PurchaseInbox;
use App\Services\Purchases\SupplierInvoiceParser;
use App\Support\CurrentCompany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PurchaseInboxTaxTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('identification');
            $table->string('name');
            $table->boolean('is_supplier');
        });
        Schema::create('taxes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('type');
            $table->decimal('percentage', 8, 4);
            $table->boolean('fixed_value');
            $table->boolean('active');
            $table->string('name')->nullable();
            $table->unsignedBigInteger('purchases_account_id')->nullable();
        });
        Schema::create('document_types', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('type');
            $table->boolean('active');
            $table->string('code');
        });
        Schema::create('purchase_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('contact_id');
            $table->string('type');
            $table->unsignedBigInteger('document_type_id');
            $table->string('source')->nullable();
            $table->integer('number')->nullable();
            $table->string('name')->nullable();
            $table->date('date')->nullable();
            $table->date('due_date')->nullable();
            $table->string('supplier_prefix')->nullable();
            $table->string('supplier_number')->nullable();
            $table->unsignedBigInteger('cost_center_id')->nullable();
            $table->unsignedBigInteger('related_document_id')->nullable();
            $table->string('related_name')->nullable();
            $table->string('currency')->nullable();
            $table->decimal('exchange_rate', 18, 6)->nullable();
            foreach (['subtotal', 'discount', 'tax_total', 'withholding_total', 'total', 'balance'] as $name) {
                $table->decimal($name, 18, 2)->default(0);
            }
            $table->text('observations')->nullable();
            $table->string('status')->nullable();
            $table->string('dian_status')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
        Schema::create('contact_people', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('contact_id');
        });
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->boolean('active');
            $table->boolean('transactional');
            $table->string('code');
        });
        foreach (['products', 'fixed_assets'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id');
            });
        }
        Schema::create('purchase_document_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('purchase_document_id');
            $table->integer('position');
            $table->string('item_type');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('account_id')->nullable();
            $table->string('code')->nullable();
            $table->string('description');
            $table->unsignedBigInteger('warehouse_id')->nullable();
            foreach (['quantity', 'price', 'discount', 'subtotal', 'tax_total', 'total', 'tax_percentage'] as $name) {
                $table->decimal($name, 18, 6)->nullable();
            }
        });
        Schema::create('purchase_document_item_taxes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('purchase_document_item_id');
            $table->unsignedBigInteger('tax_id');
            $table->string('name');
            $table->string('type');
            $table->decimal('percentage', 8, 4);
            $table->decimal('value', 18, 2);
        });
        Schema::create('purchase_document_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('purchase_document_id');
            $table->unsignedBigInteger('payment_method_id')->nullable();
            $table->string('name');
            $table->decimal('value', 18, 2);
            $table->date('due_date')->nullable();
        });
        Schema::create('dian_inbox_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('cufe');
            $table->string('document_class');
            $table->string('related_cufe')->nullable();
            $table->string('status');
            $table->unsignedBigInteger('purchase_document_id')->nullable();
        });
        Schema::create('ledger_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->date('date');
            $table->string('account_code');
            $table->unsignedBigInteger('account_id');
            $table->string('identification')->nullable();
            $table->string('branch');
            $table->string('contact_name')->nullable();
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->string('document');
            $table->string('document_type');
            $table->decimal('debit', 18, 2);
            $table->decimal('credit', 18, 2);
            $table->string('source');
        });

        DB::table('contacts')->insert(['id' => 1, 'company_id' => 1, 'identification' => '123', 'name' => 'Proveedor', 'is_supplier' => true]);
        DB::table('taxes')->insert([
            ['id' => 1, 'company_id' => 1, 'type' => 'IVA', 'percentage' => 8, 'fixed_value' => false, 'active' => true],
            ['id' => 2, 'company_id' => 1, 'type' => 'Impoconsumo', 'percentage' => 8, 'fixed_value' => false, 'active' => true],
            ['id' => 3, 'company_id' => 2, 'type' => 'Impoconsumo', 'percentage' => 5, 'fixed_value' => false, 'active' => true],
            ['id' => 4, 'company_id' => 1, 'type' => 'Impoconsumo', 'percentage' => 5, 'fixed_value' => false, 'active' => false],
            ['id' => 5, 'company_id' => 1, 'type' => 'Impoconsumo', 'percentage' => 5, 'fixed_value' => true, 'active' => true],
        ]);
        DB::table('accounts')->insert([
            ['id' => 1, 'company_id' => 1, 'active' => true, 'transactional' => true, 'code' => '53959501'],
            ['id' => 2, 'company_id' => 1, 'active' => false, 'transactional' => true, 'code' => '123'],
            ['id' => 3, 'company_id' => 2, 'active' => true, 'transactional' => true, 'code' => '123'],
            ['id' => 4, 'company_id' => 1, 'active' => true, 'transactional' => true, 'code' => '22050501'],
            ['id' => 5, 'company_id' => 1, 'active' => true, 'transactional' => true, 'code' => '24081001'],
        ]);
        CurrentCompany::set(1);
    }

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        foreach (['ledger_lines', 'dian_inbox_documents', 'purchase_document_payments', 'purchase_document_item_taxes', 'purchase_document_items', 'fixed_assets', 'products', 'accounts', 'contact_people', 'purchase_documents', 'document_types', 'taxes', 'contacts'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_initial_matches_tax_by_dian_code_and_rate_and_warns_when_unmatched(): void
    {
        $line = ['description' => 'Producto', 'quantity' => 1, 'price' => 100, 'subtotal' => 100, 'tax' => 0, 'has_discount' => false];
        $data = [
            'supplier' => ['nit' => '123'], 'number' => 'FC1', 'date' => '2026-01-01', 'due_date' => '',
            'payment_means' => '1', 'kind' => 'Factura electrónica', 'cufe' => 'test',
            'totals' => ['rounding' => 0.0],
            'lines' => [
                $line + ['tax_scheme' => '04', 'tax_percent' => 8],
                $line + ['tax_scheme' => '01', 'tax_percent' => 8],
                $line + ['tax_scheme' => '04', 'tax_percent' => 5],
                $line + ['tax_scheme' => '99', 'tax_percent' => 8],
                $line + ['tax_scheme' => '', 'tax_percent' => 0],
                ['tax' => 1] + $line + ['tax_scheme' => '04', 'tax_percent' => 0],
            ],
        ];
        $initial = $this->initial($data);

        $this->assertSame([2, 1, null, null, null, null], array_column($initial['items'], 'tax_id'));
        $this->assertCount(3, $initial['import_tax_warnings']);
        $this->assertStringContainsString('Ítem 3', $initial['import_tax_warnings'][0]);
        $this->assertStringContainsString('Ítem 4', $initial['import_tax_warnings'][1]);
        $this->assertStringContainsString('Ítem 6', $initial['import_tax_warnings'][2]);
    }

    public function test_initial_does_not_treat_included_tax_as_a_discount(): void
    {
        $line = ['description' => 'Producto', 'quantity' => 1, 'tax_scheme' => '04', 'tax_percent' => 8, 'has_discount' => false];
        $data = [
            'supplier' => ['nit' => '123'], 'number' => 'FC1', 'date' => '2026-01-01', 'due_date' => '',
            'payment_means' => '1', 'kind' => 'Factura electrónica', 'cufe' => 'test',
            'totals' => ['rounding' => 0.0],
            'lines' => [
                ['quantity' => 3, 'price' => 12400, 'subtotal' => 34444.44, 'tax' => 2755.56] + $line,
                ['price' => 100, 'subtotal' => 100, 'tax' => 8] + $line,
                ['price' => 108, 'subtotal' => 100, 'tax' => 8, 'has_discount' => true] + $line,
                ['price' => 100, 'subtotal' => 90, 'tax' => 7.2] + $line,
            ],
        ];
        $items = $this->initial($data)['items'];

        $this->assertSame(11481.48, $items[0]['price']);
        $this->assertSame(0, $items[0]['discount']);
        $this->assertSame(100, $items[1]['price']);
        $this->assertSame(0, $items[1]['discount']);
        $this->assertSame(108, $items[2]['price']);
        $this->assertSame(8.0, $items[2]['discount']);
        $this->assertSame(10.0, $items[3]['discount']);
    }

    public function test_initial_selects_purchase_note_types_and_uses_invoice_payment_means_for_credit_default(): void
    {
        DB::table('document_types')->insert([
            ['id' => 10, 'company_id' => 1, 'type' => 'NC', 'active' => true, 'code' => 'C1'],
            ['id' => 11, 'company_id' => 1, 'type' => 'NC', 'active' => true, 'code' => 'C2'],
            ['id' => 20, 'company_id' => 1, 'type' => 'ND', 'active' => true, 'code' => '1'],
        ]);
        DB::table('purchase_documents')->insert([
            'id' => 1, 'company_id' => 1, 'contact_id' => 1, 'type' => 'FC', 'document_type_id' => 30,
            'name' => 'FC-1-1', 'status' => 'issued', 'balance' => 1000,
        ]);
        DB::table('dian_inbox_documents')->insert([
            'id' => 1, 'company_id' => 1, 'cufe' => 'base', 'document_class' => 'FC',
            'status' => 'Causada', 'purchase_document_id' => 1,
        ]);

        $base = [
            'supplier' => ['nit' => '123'], 'number' => 'NC1', 'date' => '2026-01-01', 'due_date' => '',
            'payment_means' => '1', 'kind' => 'Nota crédito', 'cufe' => 'credit-note', 'related_cufe' => 'base',
            'totals' => ['rounding' => 0.0], 'lines' => [],
        ];
        $creditNote = $this->initialFor($base, 'NC');
        $debitNote = $this->initialFor(array_replace($base, ['number' => 'ND1', 'cufe' => 'debit-note', 'kind' => 'Nota débito']), 'ND');
        $creditTerms = $this->initialFor(array_replace($base, ['payment_means' => '2', 'cufe' => 'credit-terms']), 'NC');

        $this->assertSame(10, $creditNote['document_type']);
        $this->assertFalse($creditNote['credit']);
        $this->assertSame(20, $debitNote['document_type']);
        $this->assertTrue($creditTerms['credit']);
        $this->assertSame('ND', DocumentFormController::FORMS['compras/notas-debito/crear']['doc']);
    }

    public function test_initial_uses_fallback_types_when_purchase_document_types_are_not_configured(): void
    {
        DB::table('purchase_documents')->insert([
            'id' => 1, 'company_id' => 1, 'contact_id' => 1, 'type' => 'FC', 'document_type_id' => 30,
            'name' => 'FC-1-1', 'status' => 'issued', 'balance' => 1000,
        ]);
        DB::table('dian_inbox_documents')->insert([
            'id' => 1, 'company_id' => 1, 'cufe' => 'base', 'document_class' => 'FC',
            'status' => 'Causada', 'purchase_document_id' => 1,
        ]);
        $data = [
            'supplier' => ['nit' => '123'], 'number' => 'NC1', 'date' => '2026-01-01', 'due_date' => '',
            'payment_means' => '1', 'kind' => 'Nota', 'cufe' => 'note', 'related_cufe' => 'base',
            'totals' => ['rounding' => 0.0], 'lines' => [],
        ];

        $this->assertSame('NC-C1', $this->initialFor($data, 'NC')['document_type']);
        $this->assertSame('ND-1', $this->initialFor($data, 'ND')['document_type']);
    }

    public function test_rounding_is_accounted_as_an_untaxed_line_with_both_signs(): void
    {
        $registrar = app(TradeRegistrar::class);
        foreach ([1.07, -1.07] as $rounding) {
            $data = [
                'supplier' => ['nit' => '123'], 'number' => 'FC1', 'date' => '2026-01-01', 'due_date' => '',
                'payment_means' => '1', 'kind' => 'Factura electrónica', 'cufe' => 'test',
                'lines' => [], 'totals' => ['rounding' => $rounding],
            ];
            $line = $this->initial($data)['items'][0];
            $this->assertSame('Cuenta contable', $line['type']);
            $this->assertSame('Ajuste por redondeo', $line['description']);
            $this->assertSame($rounding, $line['price']);
            $line['account_id'] = 1;
            $calc = $registrar->calculate(['items' => [
                ['account_id' => 1, 'quantity' => 1, 'price' => 79747, 'tax_id' => 1],
                $line,
            ]], true);
            $this->assertSame(round(79747 * 1.08 + $rounding, 2), $calc['total']);
            $this->assertSame(0.0, $calc['lines'][1]['tax']);
            $this->assertSame($rounding, $calc['lines'][1]['base']);
        }
    }

    public function test_rounding_requires_an_active_account_from_the_current_company(): void
    {
        $inbox = new PurchaseInbox(new SupplierInvoiceParser, new InvoiceProductMatcher);
        $inbox->validateRoundingAccount(1);
        foreach ([null, 2, 3] as $account) {
            try {
                $inbox->validateRoundingAccount($account);
                $this->fail('Se aceptó una cuenta inválida para el redondeo.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('items', $e->errors());
            }
        }
    }

    public function test_register_persists_and_posts_the_rounding_line(): void
    {
        DB::table('taxes')->insert(['id' => 6, 'company_id' => 1, 'type' => 'IVA', 'percentage' => 19, 'fixed_value' => false, 'active' => true, 'name' => 'IVA 19%', 'purchases_account_id' => 5]);
        $numbering = new class extends Numbering {
            private int $number = 0;

            public function assertOpen(string $date): void {}
            public function type(mixed $value, string $expected, array $fallbacks = []): DocumentType
            {
                return (new DocumentType)->forceFill(['id' => 1, 'electronic_type' => 'NoElectronic']);
            }
            public function take(DocumentType $type, ?string $table = null): array
            {
                $number = ++$this->number;

                return [$number, 'FC-1-'.$number];
            }
        };
        $registrar = new TradeRegistrar($numbering, new AccountResolver, app(InventoryService::class));
        $enabled = AuditLog::$enabled;
        AuditLog::$enabled = false;
        try {
            foreach ([[1.07, '1.07', '94900.00'], [-1.07, '-1.07', '94897.86']] as [$amount, $lineTotal, $total]) {
                $doc = $registrar->register(['doc' => 'FC', 'purchase' => true, 'payments' => true], [
                    'date' => '2026-01-01', 'document_type' => 1, 'contact_id' => 1, 'credit' => true,
                    'items' => [
                        ['account_id' => 1, 'quantity' => 1, 'price' => 79747, 'tax_id' => 6],
                        ['account_id' => 1, 'description' => 'Ajuste por redondeo', 'quantity' => 1, 'price' => $amount, 'discount' => 0, 'tax_code' => 'ZZ'],
                    ],
                ]);
                $this->assertSame($total, $doc->total);
                $this->assertSame($lineTotal, $doc->items()->where('description', 'Ajuste por redondeo')->first()->total);
                $this->assertSame((float) $total, (float) DB::table('purchase_document_payments')->where('purchase_document_id', $doc->id)->sum('value'));
                $this->assertSame((float) $total, round((float) DB::table('ledger_lines')->where('document', $doc->name)->sum('debit'), 2));
                $this->assertSame((float) $total, round((float) DB::table('ledger_lines')->where('document', $doc->name)->sum('credit'), 2));
            }
        } finally {
            AuditLog::$enabled = $enabled;
        }
    }

    public function test_extra_non_deductible_tax_becomes_its_own_untaxed_line(): void
    {
        DB::table('taxes')->insert(['id' => 7, 'company_id' => 1, 'type' => 'IVA', 'percentage' => 19, 'fixed_value' => false, 'active' => true]);
        $data = [
            'supplier' => ['nit' => '123'], 'number' => 'E6139321529', 'date' => '2026-12-16', 'due_date' => '',
            'payment_means' => '1', 'kind' => 'Factura electrónica', 'cufe' => 'test',
            'totals' => ['rounding' => 0.0, 'subtotal' => 25000.0, 'discount' => 0.0, 'charges' => 0.0, 'total' => 29800.0],
            'lines' => [[
                'description' => 'Cargos Fijos', 'quantity' => 1, 'price' => 25000, 'subtotal' => 25000, 'tax' => 4750, 'has_discount' => false,
                'tax_scheme' => '01', 'tax_percent' => 19,
                'extra_taxes' => [['scheme' => '04', 'name' => 'INC', 'percent' => 4.0, 'base' => 1250.0, 'amount' => 50.0]],
            ]],
        ];
        $initial = $this->initial($data);

        $this->assertCount(2, $initial['items']);
        $this->assertSame(7, $initial['items'][0]['tax_id']);
        $extra = $initial['items'][1];
        $this->assertSame('Cuenta contable', $extra['type']);
        $this->assertNull($extra['item_id']);
        $this->assertNull($extra['tax_id']);
        $this->assertSame(1, $extra['quantity']);
        $this->assertSame(50.0, $extra['price']);
        $this->assertStringContainsString('Impuesto al consumo 4 %', $extra['description']);
        $this->assertStringContainsString('no descontable', $extra['description']);
        $this->assertSame([], array_values(array_filter($initial['import_tax_warnings'], fn ($w) => str_contains($w, 'no coincide'))));
        $this->assertNotEmpty(array_filter($initial['import_tax_warnings'], fn ($w) => str_contains($w, 'Ítem 2') && str_contains($w, 'cuenta')));
    }

    public function test_warns_when_the_imported_total_differs_from_the_invoice_total(): void
    {
        DB::table('taxes')->insert(['id' => 7, 'company_id' => 1, 'type' => 'IVA', 'percentage' => 19, 'fixed_value' => false, 'active' => true]);
        $data = [
            'supplier' => ['nit' => '123'], 'number' => 'FC1', 'date' => '2026-12-16', 'due_date' => '',
            'payment_means' => '1', 'kind' => 'Factura electrónica', 'cufe' => 'test',
            'totals' => ['rounding' => 0.0, 'subtotal' => 100.0, 'discount' => 0.0, 'charges' => 0.0, 'total' => 150.0],
            'lines' => [['description' => 'Producto', 'quantity' => 1, 'price' => 100, 'subtotal' => 100, 'tax' => 19, 'has_discount' => false, 'tax_scheme' => '01', 'tax_percent' => 19]],
        ];
        $warnings = $this->initial($data)['import_tax_warnings'];

        $this->assertNotEmpty(array_filter($warnings, fn ($w) => str_contains($w, 'no coincide') && str_contains($w, '119') && str_contains($w, '150')));
    }

    public function test_no_total_warning_when_the_invoice_total_matches(): void
    {
        DB::table('taxes')->insert(['id' => 7, 'company_id' => 1, 'type' => 'IVA', 'percentage' => 19, 'fixed_value' => false, 'active' => true]);
        $data = [
            'supplier' => ['nit' => '123'], 'number' => 'FC1', 'date' => '2026-12-16', 'due_date' => '',
            'payment_means' => '1', 'kind' => 'Factura electrónica', 'cufe' => 'test',
            'totals' => ['rounding' => 0.0, 'subtotal' => 100.0, 'discount' => 0.0, 'charges' => 0.0, 'total' => 119.0],
            'lines' => [['description' => 'Producto', 'quantity' => 1, 'price' => 100, 'subtotal' => 100, 'tax' => 19, 'has_discount' => false, 'tax_scheme' => '01', 'tax_percent' => 19]],
        ];

        $this->assertSame([], $this->initial($data)['import_tax_warnings']);
    }

    private function initial(array $data): array
    {
        return $this->initialFor($data, 'FC');
    }

    private function initialFor(array $data, string $documentClass): array
    {
        $matcher = new class extends InvoiceProductMatcher {
            public function suggestions(DianInboxDocument $doc, array $data): array
            {
                return [];
            }
        };
        $inbox = new class(new SupplierInvoiceParser, $matcher, $data) extends PurchaseInbox {
            public function __construct(SupplierInvoiceParser $parser, InvoiceProductMatcher $matcher, private array $data)
            {
                parent::__construct($parser, $matcher);
            }

            public function parse(DianInboxDocument $doc): array
            {
                return $this->data;
            }
        };
        return $inbox->initial(new DianInboxDocument([
            'document_class' => $documentClass, 'related_cufe' => $data['related_cufe'] ?? null, 'status' => 'Pendiente',
        ]));
    }
}
