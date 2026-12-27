<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_statement_lines_matches', function (Blueprint $table): void {
            $table->foreignId('bank_statement_line_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('bank_statement_lines_matches')->whereNull('bank_statement_line_id')->exists()) {
            throw new RuntimeException('No se puede revertir mientras haya conciliaciones solo de movimientos contables.');
        }

        Schema::table('bank_statement_lines_matches', function (Blueprint $table): void {
            $table->foreignId('bank_statement_line_id')->nullable(false)->change();
        });
    }
};
