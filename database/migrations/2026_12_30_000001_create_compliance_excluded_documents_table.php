<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('compliance_excluded_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('document', 40);
            $table->string('kind', 10);
            $table->timestamps();
            $table->unique(['company_id', 'document']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compliance_excluded_documents');
    }
};
