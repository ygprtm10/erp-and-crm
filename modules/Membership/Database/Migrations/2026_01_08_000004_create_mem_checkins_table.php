<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the mem_checkins table recording member facility check-in and check-out visits.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('mem_checkins', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('subscription_id')->constrained('mem_subscriptions')->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('crm_contacts')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('core_branches')->nullOnDelete();
            $table->dateTime('checked_in_at');
            $table->dateTime('checked_out_at')->nullable();
            $table->string('method', 20)->default('qr_scan');
            $table->unsignedTinyInteger('visits_deducted')->default(0);
            $table->foreignId('checked_in_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'subscription_id', 'checked_in_at'], 'mem_checkins_company_sub_checked_in_idx');
            $table->index(['company_id', 'branch_id', 'checked_in_at'], 'mem_checkins_company_branch_checked_in_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mem_checkins');
    }
};

