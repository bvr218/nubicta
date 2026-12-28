<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statement_lines_matches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('bank_statement_line_id')->constrained()->cascadeOnDelete();
            $t->foreignId('ledger_line_id')->nullable()->constrained('ledger_lines')->nullOnDelete();
            $t->uuid('match_group_id')->index();
            $t->string('match_type', 12)->nullable();
            $t->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->unique(['bank_statement_line_id', 'ledger_line_id'], 'bank_line_ledger_match_unique');
            $t->index('ledger_line_id', 'bank_matches_ledger_line_index');
        });

        DB::table('bank_statement_lines')
            ->where(fn ($query) => $query->whereNotNull('ledger_line_id')->orWhereNotNull('journal_entry_id'))
            ->orderBy('id')
            ->chunkById(500, function ($lines): void {
                $now = now();
                $matches = $lines->map(fn ($line) => [
                    'bank_statement_line_id' => $line->id,
                    'ledger_line_id' => $line->ledger_line_id,
                    'match_group_id' => (string) Str::uuid(),
                    'match_type' => $line->match_type,
                    'journal_entry_id' => $line->journal_entry_id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();
                DB::table('bank_statement_lines_matches')->insert($matches);
            });

        Schema::table('bank_statement_lines', function (Blueprint $t) {
            $t->dropConstrainedForeignId('ledger_line_id');
            $t->dropConstrainedForeignId('journal_entry_id');
            $t->dropColumn('match_type');
        });
    }

    public function down(): void
    {
        $multipleStatementMatches = DB::table('bank_statement_lines_matches')
            ->select('bank_statement_line_id')->groupBy('bank_statement_line_id')->havingRaw('count(*) > 1')->exists();
        $multipleLedgerMatches = DB::table('bank_statement_lines_matches')
            ->whereNotNull('ledger_line_id')->select('ledger_line_id')->groupBy('ledger_line_id')->havingRaw('count(*) > 1')->exists();

        if ($multipleStatementMatches || $multipleLedgerMatches) {
            throw new RuntimeException('No se puede revertir la conciliación múltiple a relaciones uno a uno.');
        }

        Schema::table('bank_statement_lines', function (Blueprint $t) {
            $t->foreignId('ledger_line_id')->nullable()->constrained('ledger_lines')->nullOnDelete();
            $t->string('match_type', 12)->nullable();
            $t->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
        });

        DB::table('bank_statement_lines_matches')->orderBy('id')->each(function ($match): void {
            DB::table('bank_statement_lines')->where('id', $match->bank_statement_line_id)->update([
                'ledger_line_id' => $match->ledger_line_id,
                'match_type' => $match->match_type,
                'journal_entry_id' => $match->journal_entry_id,
            ]);
        });

        Schema::dropIfExists('bank_statement_lines_matches');
    }
};
