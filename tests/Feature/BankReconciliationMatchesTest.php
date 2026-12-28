<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Services\Banks\BankReconciler;
use App\Services\Documents\DocumentReverser;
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
            'transactional' => true, 'created_at' => now(), 'updated_at' => now(),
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

    private function bankLine(float $amount): int
    {
        $statementId = DB::table('bank_statements')->insertGetId([
            'company_id' => $this->company->id, 'bank_account_id' => $this->bank->id,
            'file_name' => 'extracto.csv', 'created_at' => now(), 'updated_at' => now(),
        ]);
        static $number = 0;
        $number++;

        return DB::table('bank_statement_lines')->insertGetId([
            'bank_statement_id' => $statementId, 'company_id' => $this->company->id, 'bank_account_id' => $this->bank->id,
            'date' => '2026-12-01', 'description' => 'Movimiento de prueba', 'amount' => $amount,
            'fingerprint' => sha1((string) $number), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function ledgerLine(float $amount): int
    {
        static $number = 0;
        $number++;

        return DB::table('ledger_lines')->insertGetId([
            'company_id' => $this->company->id, 'date' => '2026-12-01', 'account_code' => '111005',
            'account_id' => $this->bank->account_id, 'document' => 'CC-1-'.$number, 'document_type' => 'CC',
            'debit' => $amount, 'credit' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
