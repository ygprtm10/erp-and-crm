<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds idempotent renewal invoice tracking and optional unit labels to mem_subscriptions and trx_orders.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('trx_orders', function (Blueprint $table): void {
            $table->foreignId('renewal_for_membership_id')
                ->nullable()
                ->after('salesperson_employee_id')
                ->constrained('mem_subscriptions')
                ->nullOnDelete();

            $table->index(
                ['company_id', 'renewal_for_membership_id'],
                'trx_orders_company_renewal_membership_idx',
            );
        });

        Schema::table('mem_subscriptions', function (Blueprint $table): void {
            $table->string('unit_label', 100)
                ->nullable()
                ->after('member_code');
            $table->foreignId('pending_renewal_order_id')
                ->nullable()
                ->after('last_order_id')
                ->constrained('trx_orders')
                ->nullOnDelete();
            $table->dateTime('last_billed_cycle_end')
                ->nullable()
                ->after('expires_at');

            $table->index(
                ['company_id', 'pending_renewal_order_id'],
                'mem_subs_company_pending_renewal_idx',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('mem_subscriptions', function (Blueprint $table): void {
            $table->dropIndex('mem_subs_company_pending_renewal_idx');
            $table->dropConstrainedForeignId('pending_renewal_order_id');
            $table->dropColumn([
                'unit_label',
                'last_billed_cycle_end',
            ]);
        });

        Schema::table('trx_orders', function (Blueprint $table): void {
            $table->dropIndex('trx_orders_company_renewal_membership_idx');
            $table->dropConstrainedForeignId('renewal_for_membership_id');
        });
    }
};
