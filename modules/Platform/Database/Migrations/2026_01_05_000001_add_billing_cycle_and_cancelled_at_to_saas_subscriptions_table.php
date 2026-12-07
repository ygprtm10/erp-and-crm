<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds nullable billing_cycle and cancelled_at columns to saas_subscriptions for Kledo-style billing and cancellation tracking.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('saas_subscriptions', function (Blueprint $table): void {
            if (! Schema::hasColumn('saas_subscriptions', 'billing_cycle')) {
                $table->string('billing_cycle', 20)->nullable()->after('duration_months');
            }

            if (! Schema::hasColumn('saas_subscriptions', 'cancelled_at')) {
                $table->timestamp('cancelled_at')->nullable()->after('paid_at');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('saas_subscriptions', function (Blueprint $table): void {
            $columns = array_values(array_filter([
                'billing_cycle',
                'cancelled_at',
            ], static fn (string $column): bool => Schema::hasColumn('saas_subscriptions', $column)));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
