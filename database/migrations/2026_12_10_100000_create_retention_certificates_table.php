<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Certificados de retención que los clientes deben expedirle a la empresa (retenciones que nos practicaron). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('retention_certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->unsignedSmallInteger('year');
            $table->foreignId('contact_id')->constrained();
            $table->string('status', 12)->default('pendiente'); // pendiente | solicitado | recibido
            $table->timestamp('requested_at')->nullable();
            $table->unsignedSmallInteger('request_count')->default(0);
            $table->string('sent_to', 500)->nullable();
            $table->timestamp('received_at')->nullable();
            $table->decimal('certified_amount', 18, 2)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'year', 'contact_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retention_certificates');
    }
};
