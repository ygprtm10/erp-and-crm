<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates generic recurring invoice tables and adds DB-level idempotency columns on trx_orders.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('trx_recurring_invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('core_branches')->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('crm_contacts')->nullOnDelete();
            $table->string('name', 160);
            $table->string('frequency', 24)->default('monthly');
            $table->unsignedSmallInteger('interval_count')->default(1);
            $table->unsignedTinyInteger('day_of_month')->nullable();
            $table->unsignedSmallInteger('due_days')->default(7);
            $table->date('next_run_date');
            $table->timestamp('last_run_at')->nullable();
            $table->date('end_date')->nullable();
            $table->string('status', 24)->default('active');
            $table->boolean('auto_send_whatsapp')->default(true);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'status', 'next_run_date'], 'trx_recurring_due_lookup_index');
        });

        Schema::create('trx_recurring_invoice_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('recurring_invoice_id')->constrained('trx_recurring_invoices')->cascadeOnDelete();
            $table->foreignId('product_variant_id')->constrained('core_product_variants')->cascadeOnDelete();
            $table->string('item_name', 255);
            $table->string('unit', 32);
            $table->decimal('quantity', 19, 4);
            $table->decimal('unit_price', 19, 4);
            $table->timestamps();

            $table->index('recurring_invoice_id');
        });

        Schema::table('trx_orders', function (Blueprint $table): void {
            $table->foreignId('recurring_invoice_id')
                ->nullable()
                ->after('pos_shift_id')
                ->constrained('trx_recurring_invoices')
                ->nullOnDelete();
            $table->string('billing_period_key', 32)
                ->nullable()
                ->after('recurring_invoice_id');

            $table->unique(['recurring_invoice_id', 'billing_period_key'], 'trx_orders_recurring_period_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('trx_orders', function (Blueprint $table): void {
            $table->dropUnique('trx_orders_recurring_period_unique');
            $table->dropConstrainedForeignId('recurring_invoice_id');
            $table->dropColumn('billing_period_key');
        });

        Schema::dropIfExists('trx_recurring_invoice_items');
        Schema::dropIfExists('trx_recurring_invoices');
    }
};

