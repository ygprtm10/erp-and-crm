<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the whatsapp_notification_logs table for Fonnte delivery audit and idempotency checks.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('whatsapp_notification_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('recipient_phone', 30);
            $table->string('event_type', 48);
            $table->text('message_body');
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('status', 24)->default('queued');
            $table->json('provider_response')->nullable();
            $table->string('error_message', 255)->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'event_type', 'status', 'created_at'], 'wa_logs_company_event_status_created_idx');
            $table->index(['company_id', 'reference_type', 'reference_id', 'event_type'], 'wa_logs_company_ref_event_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('whatsapp_notification_logs');
    }
};

