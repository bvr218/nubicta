<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Vencimientos tributarios de la empresa (IVA, retención, renta y los que agregue el usuario) con su estado y lo declarado. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_deadlines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('obligation', 20);
            $t->string('label', 160);
            $t->date('period_from')->nullable();
            $t->date('period_to')->nullable();
            $t->date('due_date');
            $t->boolean('confirmed')->default(false);
            $t->boolean('generated')->default(true);
            $t->string('status', 20)->default('pendiente');
            $t->json('declared')->nullable();
            $t->json('alerted')->nullable();
            $t->string('notes', 1000)->nullable();
            $t->timestamp('filed_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'obligation', 'label'], 'tax_deadlines_label_unique');
            $t->index(['company_id', 'due_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_deadlines');
    }
};
