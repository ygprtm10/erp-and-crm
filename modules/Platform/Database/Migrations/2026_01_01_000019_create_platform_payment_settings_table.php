<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the singleton platform_payment_settings table for Platform-owned Midtrans configuration (SaaS billing only).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('platform_payment_settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('is_enabled')->default(false);
            $table->string('environment', 20)->default('sandbox');
            $table->string('merchant_id', 100)->nullable();
            $table->text('client_key')->nullable();
            $table->text('server_key')->nullable();
            $table->string('payment_display_mode', 20)->default('both');
            $table->string('default_payment_mode', 20)->default('snap');
            $table->json('enabled_core_channels')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('platform_payment_settings');
    }
};

