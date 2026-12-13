<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generations', function (Blueprint $table) {
            $table->id();
            // Null on user delete: money history must survive for the admin report.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            // Null until Pixelforge accepts it.
            $table->string('provider_id')->nullable()->unique();
            $table->uuid('idempotency_key')->unique();
            $table->string('status')->index();

            $table->text('prompt');
            $table->string('size');
            $table->string('quality');
            $table->json('reference_images');
            // Pixelforge's rates on the generation object, fixed when it was created.
            $table->json('rates')->nullable();

            // All amounts are integer nanodollars ($1 = 1,000,000,000).
            $table->bigInteger('estimated_nano');
            $table->bigInteger('max_nano');
            $table->bigInteger('provider_cost_nano')->nullable();
            $table->bigInteger('charge_nano')->nullable();
            $table->json('usage')->nullable();

            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();

            // Pixelforge's own timestamps. Billing day = UTC date of completed_at.
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('generations');
    }
};
