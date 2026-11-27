<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the mem_freeze_logs table recording subscription freeze and unfreeze audit history.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('mem_freeze_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('subscription_id')->constrained('mem_subscriptions')->cascadeOnDelete();
            $table->dateTime('frozen_at');
            $table->dateTime('planned_unfreeze_at')->nullable();
            $table->dateTime('unfrozen_at')->nullable();
            $table->unsignedSmallInteger('days_extended')->default(0);
            $table->string('reason', 255);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'subscription_id', 'frozen_at'], 'mem_freeze_logs_company_sub_frozen_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mem_freeze_logs');
    }
};

