<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Contact;
use App\Models\DocumentType;
use App\Models\JournalEntry;
use App\Services\Banks\BankReconciler;
use App\Services\Documents\DocumentReverser;
use App\Services\Documents\JournalRegistrar;
use App\Services\Documents\Numbering;
use App\Support\CurrentCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class BankReconciliationMatchesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private BankAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::set(null);
        $this->company = Company::create([
            'nit' => '900123456', 'dv' => '1', 'business_name' => 'Empresa Prueba SAS',
            'municipality_code' => '73001', 'department_code' => '73',
        ]);
        CurrentCompany::set($this->company->id);

        $accountId = DB::table('accounts')->insertGetId([
            'company_id' => $this->company->id, 'code' => '111005', 'name' => 'Banco prueba',
            'level' => 5, 'nature' => 'debito', 'category' => 'Caja - Bancos',
            'transactional' => true, 'requires_third_party' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $bankId = DB::table('bank_accounts')->insertGetId([
            'company_id' => $this->company->id, 'account_id' => $accountId, 'name' => 'Banco prueba',
            'kind' => 'banco', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->bank = BankAccount::query()->findOrFail($bankId);
    }

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        parent::tearDown();
    }

    public function test_creates_bank_contact_when_counter_account_requires_a_third_party(): void
    {
        $bankNit = '830123456';
        $this->bank->update(['bank_nit' => $bankNit]);
        $counterAccountId = DB::table('accounts')->insertGetId([
            'company_id' => $this->company->id, 'code' => '51159501', 'name' => 'GMF',
            'level' => 5, 'nature' => 'debito', 'transactional' => true, 'requires_third_party' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $bankLine = $this->bankLine(100);
        $documentType = new DocumentType();
        $documentType->id = 1;

        $this->mock(Numbering::class, fn ($mock) => $mock->shouldReceive('journalType')
            ->once()->with('1', 'Comprobante contable')->andReturn($documentType));
        $this->mock(JournalRegistrar::class, function ($mock): void {
            $mock->shouldReceive('journal')->once()->andReturnUsing(function (array $data): JournalEntry {
                foreach ($data['items'] as $item) {
                    DB::table('ledger_lines')->insert([
                        'company_id' => $this->company->id,
                        'date' => $data['date'],
                        'account_code' => DB::table('accounts')->where('id', $item['account_id'])->value('code'),
                        'account_id' => $item['account_id'],
                        'contact_id' => $item['contact_id'],
                        'document' => 'CC-1-1',
                        'document_type' => 'CC',
                        'debit' => $item['debit'],
                        'credit' => $item['credit'],
                        'source' => 'erp',
                    ]);
                }

                $entry = new JournalEntry();
                $entry->name = 'CC-1-1';

                return $entry;
            });
        });

        app(BankReconciler::class)->post($bankLine, 'gmf');

        $contact = Contact::query()->where('identification', $bankNit)->firstOrFail();
        $this->assertSame('Banco prueba', $contact->name);
        $this->assertTrue($contact->is_other);
        $this->assertSame($contact->id, DB::table('ledger_lines')->where('document', 'CC-1-1')
            ->where('account_id', $counterAccountId)->value('contact_id'));
    }

    public function test_requires_bank_nit_before_posting_when_an_account_requires_a_third_party(): void
    {
        DB::table('accounts')->insert([
            'company_id' => $this->company->id, 'code' => '51159501', 'name' => 'GMF',
            'level' => 5, 'nature' => 'debito', 'transactional' => true, 'requires_third_party' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $bankLine = $this->bankLine(100);

        try {
            app(BankReconciler::class)->post($bankLine, 'gmf');
            $this->fail('Debe solicitarse el NIT del banco antes de contabilizar.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('NIT del banco', $exception->getMessage());
        }

        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('contacts', 0);
    }

    public function test_syncs_bank_nit_from_payment_method_to_bank_account(): void
    {
        DB::table('payment_methods')->insert([
            'company_id' => $this->company->id, 'name' => 'Banco prueba', 'type' => 'CarteraProveedor',
            'means_code' => '42', 'account_id' => $this->bank->account_id, 'bank_nit' => '830123456',
            'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        BankAccount::syncFromPaymentMethods($this->company->id);

        $this->assertDatabaseHas('bank_accounts', ['id' => $this->bank->id, 'bank_nit' => '830123456']);
    }

    public function test_matches_one_bank_line_to_many_ledger_lines_and_unmatches_the_whole_group(): void
    {
        $bankLine = $this->bankLine(100);
        $ledgerLines = [$this->ledgerLine(40), $this->ledgerLine(60)];

        app(BankReconciler::class)->match([$bankLine], $ledgerLines);

        $matches = DB::table('bank_statement_lines_matches')->where('bank_statement_line_id', $bankLine)->get();
        $this->assertCount(2, $matches);
        $this->assertSame(1, $matches->pluck('match_group_id')->unique()->count());

        app(BankReconciler::class)->unmatch($bankLine);
        $this->assertDatabaseMissing('bank_statement_lines_matches', ['bank_statement_line_id' => $bankLine]);
    }

    public function test_matches_many_bank_lines_to_one_ledger_line_when_group_totals_match(): void
    {
        $bankLines = [$this->bankLine(40), $this->bankLine(60)];
        $ledgerLine = $this->ledgerLine(100);

        app(BankReconciler::class)->match($bankLines, [$ledgerLine]);

        $matches = DB::table('bank_statement_lines_matches')->whereIn('bank_statement_line_id', $bankLines)->get();
        $this->assertCount(2, $matches);
        $this->assertSame(1, $matches->pluck('match_group_id')->unique()->count());
    }

    public function test_rejects_selected_lines_when_the_group_difference_is_not_zero(): void
    {
        $bankLine = $this->bankLine(100);
        $ledgerLines = [$this->ledgerLine(40), $this->ledgerLine(50)];

        try {
            app(BankReconciler::class)->match([$bankLine], $ledgerLines);
            $this->fail('El cruce con diferencia debe rechazarse.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Diferencia', $exception->getMessage());
        }

        $this->assertDatabaseCount('bank_statement_lines_matches', 0);
    }

    public function test_reconciles_bank_only_lines_when_their_total_is_zero(): void
    {
        $bankLines = [$this->bankLine(100), $this->bankLine(-100)];

        app(BankReconciler::class)->match($bankLines, []);

        $matches = DB::table('bank_statement_lines_matches')->whereIn('bank_statement_line_id', $bankLines)->get();
        $this->assertCount(2, $matches);
        $this->assertSame(1, $matches->pluck('match_group_id')->unique()->count());
        $this->assertSame(2, $matches->whereNull('ledger_line_id')->count());
        $this->assertCount(0, app(BankReconciler::class)->summary($this->bank, '2026-12-31')['bank_only']->whereIn('id', $bankLines));

        app(BankReconciler::class)->unmatch($bankLines[0]);
        $this->assertDatabaseMissing('bank_statement_lines_matches', ['bank_statement_line_id' => $bankLines[0]]);
        $this->assertDatabaseMissing('bank_statement_lines_matches', ['bank_statement_line_id' => $bankLines[1]]);
    }

    public function test_reconciles_ledger_only_lines_when_their_total_is_zero_and_can_unmatch_them(): void
    {
        $this->bankLine(1);
        $ledgerLines = [$this->ledgerLine(100), $this->ledgerLine(-100)];

        app(BankReconciler::class)->match([], $ledgerLines);

        $matches = DB::table('bank_statement_lines_matches')->whereIn('ledger_line_id', $ledgerLines)->get();
        $this->assertCount(2, $matches);
        $this->assertSame(1, $matches->pluck('match_group_id')->unique()->count());
        $this->assertSame(2, $matches->whereNull('bank_statement_line_id')->count());
        $this->assertCount(0, app(BankReconciler::class)->summary($this->bank, '2026-12-31')['book_only']->whereIn('id', $ledgerLines));

        app(BankReconciler::class)->unmatch(null, $matches->first()->match_group_id);
        $this->assertDatabaseMissing('bank_statement_lines_matches', ['match_group_id' => $matches->first()->match_group_id]);
    }

    public function test_lists_book_lines_from_the_selected_month_when_no_statement_is_loaded(): void
    {
        $inMonth = [$this->ledgerLine(100), $this->ledgerLine(50)];
        $beforeMonth = $this->ledgerLine(10);
        DB::table('ledger_lines')->whereIn('id', $inMonth)->update(['date' => '2027-01-01']);
        DB::table('ledger_lines')->where('id', $beforeMonth)->update(['date' => '2026-12-31']);

        $summary = app(BankReconciler::class)->summary($this->bank, '2027-01-31');

        $this->assertNull($summary['from']);
        $this->assertEqualsCanonicalizing($inMonth, $summary['book_only']->pluck('id')->all());
    }

    public function test_rejects_one_sided_reconciliation_when_the_total_is_not_zero(): void
    {
        $bankLine = $this->bankLine(100);

        try {
            app(BankReconciler::class)->match([$bankLine], []);
            $this->fail('La conciliación de un solo lado con saldo distinto de cero debe rechazarse.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('suman cero', $exception->getMessage());
        }

        $this->assertDatabaseCount('bank_statement_lines_matches', 0);
    }

    public function test_deleting_journal_entry_removes_its_bank_reconciliation_match(): void
    {
        [$entry, $groupId] = $this->journalWithMatchGroup('annulled');

        app(DocumentReverser::class)->deleteJournal($entry);

        $this->assertDatabaseMissing('bank_statement_lines_matches', ['match_group_id' => $groupId]);
    }

    public function test_editing_journal_entry_removes_the_whole_match_group_before_ledger_lines_are_reversed(): void
    {
        [$entry, $groupId] = $this->journalWithMatchGroup('posted');

        app(DocumentReverser::class)->prepareEdit($entry);

        $this->assertDatabaseMissing('bank_statement_lines_matches', ['match_group_id' => $groupId]);
    }

    private function journalWithMatchGroup(string $status): array
    {
        $entryId = DB::table('journal_entries')->insertGetId([
            'company_id' => $this->company->id, 'name' => 'CC-1-1', 'date' => '2026-12-01',
            'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $bankLineIds = [$this->bankLine(50), $this->bankLine(50)];
        $ledgerLineIds = [$this->ledgerLine(40), $this->ledgerLine(30), $this->ledgerLine(30)];
        DB::table('ledger_lines')->whereIn('id', $ledgerLineIds)->update(['document' => 'CC-1-1', 'source' => 'erp']);
        $groupId = (string) \Illuminate\Support\Str::uuid();
        $now = now();
        foreach ($bankLineIds as $bankLineId) {
            foreach ($ledgerLineIds as $ledgerLineId) {
                DB::table('bank_statement_lines_matches')->insert([
                    'bank_statement_line_id' => $bankLineId, 'ledger_line_id' => $ledgerLineId,
                    'match_group_id' => $groupId, 'match_type' => 'manual', 'journal_entry_id' => null,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        return [JournalEntry::query()->findOrFail($entryId), $groupId];
    }

    public function test_suggests_unmatched_interbank_lines_across_months_within_five_calendar_days(): void
    {
        $otherBank = $this->otherBank('Davivienda', '111006');
        $sent = $this->bankLine(-3000000, '2026-12-30');
        $received = $this->bankLine(3000000, '2027-01-04', $otherBank);
        $this->bankLine(3000000, '2027-01-05', $otherBank);
        $matched = $this->bankLine(3000000, '2027-01-02', $otherBank);
        $tooLateSent = $this->bankLine(-500000, '2026-12-30');
        $this->bankLine(500000, '2027-01-05', $otherBank);
        $ledgerLine = $this->ledgerLine(3000000, $otherBank);
        DB::table('bank_statement_lines_matches')->insert([
            'bank_statement_line_id' => $matched, 'ledger_line_id' => $ledgerLine,
            'match_group_id' => (string) \Illuminate\Support\Str::uuid(), 'match_type' => 'manual',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $reconciler = app(BankReconciler::class);
        $sentSuggestions = $reconciler->interbankSuggestions($this->bank, DB::table('bank_statement_lines')->whereIn('id', [$sent, $tooLateSent])->get());
        $receivedSuggestion = $reconciler->interbankSuggestions($otherBank, DB::table('bank_statement_lines')->where('id', $received)->get());

        $this->assertSame($received, $sentSuggestions[$sent]['id']);
        $this->assertSame('Davivienda', $sentSuggestions[$sent]['bank_name']);
        $this->assertSame($otherBank->account_id, $sentSuggestions[$sent]['account_id']);
        $this->assertArrayNotHasKey($tooLateSent, $sentSuggestions);
        $this->assertSame($this->bank->id, $receivedSuggestion[$received]['bank_id']);
    }

    private function bankLine(float $amount, string $date = '2026-12-01', ?BankAccount $bank = null): int
    {
        $bank ??= $this->bank;
        $statementId = DB::table('bank_statements')->insertGetId([
            'company_id' => $this->company->id, 'bank_account_id' => $bank->id,
            'file_name' => 'extracto.csv', 'created_at' => now(), 'updated_at' => now(),
        ]);
        static $number = 0;
        $number++;

        return DB::table('bank_statement_lines')->insertGetId([
            'bank_statement_id' => $statementId, 'company_id' => $this->company->id, 'bank_account_id' => $bank->id,
            'date' => $date, 'description' => 'Movimiento de prueba', 'amount' => $amount,
            'fingerprint' => sha1((string) $number), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function ledgerLine(float $amount, ?BankAccount $bank = null): int
    {
        $bank ??= $this->bank;
        static $number = 0;
        $number++;

        return DB::table('ledger_lines')->insertGetId([
            'company_id' => $this->company->id, 'date' => '2026-12-01', 'account_code' => '111005',
            'account_id' => $bank->account_id, 'document' => 'CC-1-'.$number, 'document_type' => 'CC',
            'debit' => max(0, $amount), 'credit' => max(0, -$amount),
        ]);
    }

    private function otherBank(string $name, string $code): BankAccount
    {
        $accountId = DB::table('accounts')->insertGetId([
            'company_id' => $this->company->id, 'code' => $code, 'name' => $name,
            'level' => 5, 'nature' => 'debito', 'category' => 'Caja - Bancos',
            'transactional' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $bankId = DB::table('bank_accounts')->insertGetId([
            'company_id' => $this->company->id, 'account_id' => $accountId, 'name' => $name,
            'kind' => 'banco', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return BankAccount::query()->findOrFail($bankId);
    }
}
