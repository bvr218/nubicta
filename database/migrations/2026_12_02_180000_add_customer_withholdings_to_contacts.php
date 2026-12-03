<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Retenciones que el cliente le practica a la empresa ({"Retefuente": tax_id, "ReteIVA": tax_id, "ReteICA": tax_id}); la factura de venta las sugiere. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->json('customer_withholdings')->nullable()->after('credit_days');
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('customer_withholdings');
        });
    }
};
