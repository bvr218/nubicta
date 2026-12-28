<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table): void {
            $table->string('bank_nit', 20)->nullable()->after('account_id');
        });

        Schema::table('bank_accounts', function (Blueprint $table): void {
            $table->string('bank_nit', 20)->nullable()->after('bank_name');
        });
    }

    public function down(): void
    {
        Schema::table('bank_accounts', function (Blueprint $table): void {
            $table->dropColumn('bank_nit');
        });

        Schema::table('payment_methods', function (Blueprint $table): void {
            $table->dropColumn('bank_nit');
        });
    }
};
