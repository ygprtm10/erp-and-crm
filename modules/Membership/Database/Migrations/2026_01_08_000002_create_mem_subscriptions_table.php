<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the mem_subscriptions table tracking active, frozen, and expired member plans.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('mem_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('crm_contacts')->restrictOnDelete();
            $table->foreignId('membership_plan_id')->constrained('mem_plans')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('core_branches')->nullOnDelete();
            $table->foreignId('last_order_id')->nullable()->constrained('trx_orders')->nullOnDelete();
            $table->string('member_code', 50);
            $table->string('qr_token', 64)->unique('mem_subscriptions_qr_token_unique');
            $table->string('status', 30)->default('active');
            $table->dateTime('starts_at');
            $table->dateTime('expires_at')->nullable();
            $table->unsignedInteger('remaining_visits')->nullable();
            $table->unsignedInteger('total_visits_used')->default(0);
            $table->dateTime('frozen_at')->nullable();
            $table->dateTime('freeze_ends_at')->nullable();
            $table->unsignedSmallInteger('total_frozen_days')->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'member_code'], 'mem_subscriptions_company_member_code_unique');
            $table->index(['company_id', 'contact_id', 'status'], 'mem_subscriptions_company_contact_status_idx');
            $table->index(['company_id', 'status', 'expires_at'], 'mem_subscriptions_company_status_expires_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mem_subscriptions');
    }
};

