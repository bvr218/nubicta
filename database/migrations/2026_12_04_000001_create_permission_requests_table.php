<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permission_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('permission', 60);
            $t->string('url', 500)->nullable();
            $t->string('status', 20)->default('pendiente');
            $t->timestamp('notified_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'permission', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permission_requests');
    }
};
