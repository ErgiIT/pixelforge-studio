<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('generation_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('type');
            // Signed nanodollars: purchases are positive, charges negative.
            $table->bigInteger('amount_nano');
            $table->timestamps();

            // The database itself refuses a second charge for one generation.
            // Purchases have generation_id = null, and NULLs never collide in a unique index.
            $table->unique(['generation_id', 'type']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_transactions');
    }
};
