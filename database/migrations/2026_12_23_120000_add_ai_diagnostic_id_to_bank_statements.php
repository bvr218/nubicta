<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_statements', function (Blueprint $table) {
            $table->char('ai_diagnostic_id', 36)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('bank_statements', function (Blueprint $table) {
            $table->dropIndex(['ai_diagnostic_id']);
            $table->dropColumn('ai_diagnostic_id');
        });
    }
};
