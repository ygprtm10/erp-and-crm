<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates Sales Return and Purchase Return tables and adds returned_credit_amount tracking columns on orders and purchase bills.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('trx_orders', function (Blueprint $table): void {
            $table->decimal('returned_credit_amount', 19, 4)->default('0.0000')->after('grand_total');
        });

        Schema::table('trx_purchase_bills', function (Blueprint $table): void {
            $table->decimal('returned_credit_amount', 19, 4)->default('0.0000')->after('paid_amount');
        });

        Schema::create('trx_sales_returns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('core_branches')->restrictOnDelete();
            $table->foreignId('order_id')->constrained('trx_orders')->restrictOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('crm_contacts')->nullOnDelete();
            $table->string('return_number', 64);
            $table->date('return_date');
            $table->string('settlement_method', 32);
            $table->foreignId('refund_account_id')->nullable()->constrained('acc_accounts')->nullOnDelete();
            $table->decimal('total_amount', 19, 4)->default('0.0000');
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('journal_entry_id')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'return_number']);
            $table->index(['company_id', 'order_id']);
            $table->index(['company_id', 'return_date']);
        });

        Schema::create('trx_sales_return_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_return_id')->constrained('trx_sales_returns')->cascadeOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained('trx_order_items')->nullOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained('core_product_variants')->nullOnDelete();
            $table->string('item_name');
            $table->decimal('quantity', 19, 4);
            $table->decimal('unit_price', 19, 4);
            $table->decimal('subtotal', 19, 4);
            $table->timestamps();

            $table->index(['sales_return_id', 'order_item_id'], 'trx_sales_ret_items_ret_order_item_idx');
        });

        Schema::create('trx_purchase_returns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('core_branches')->restrictOnDelete();
            $table->foreignId('purchase_bill_id')->constrained('trx_purchase_bills')->restrictOnDelete();
            $table->foreignId('contact_id')->constrained('crm_contacts')->restrictOnDelete();
            $table->string('return_number', 64);
            $table->date('return_date');
            $table->string('settlement_method', 32);
            $table->foreignId('refund_account_id')->nullable()->constrained('acc_accounts')->nullOnDelete();
            $table->decimal('total_amount', 19, 4)->default('0.0000');
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('journal_entry_id')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'return_number']);
            $table->index(['company_id', 'purchase_bill_id']);
            $table->index(['company_id', 'return_date']);
        });

        Schema::create('trx_purchase_return_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_return_id')->constrained('trx_purchase_returns')->cascadeOnDelete();
            $table->foreignId('purchase_bill_item_id')->nullable()->constrained('trx_purchase_bill_items')->nullOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained('core_product_variants')->nullOnDelete();
            $table->string('item_name');
            $table->decimal('quantity', 19, 4);
            $table->decimal('unit_cost', 19, 4);
            $table->decimal('subtotal', 19, 4);
            $table->timestamps();

            $table->index(['purchase_return_id', 'purchase_bill_item_id'], 'trx_purch_ret_items_ret_bill_item_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('trx_purchase_return_items');
        Schema::dropIfExists('trx_purchase_returns');
        Schema::dropIfExists('trx_sales_return_items');
        Schema::dropIfExists('trx_sales_returns');

        Schema::table('trx_purchase_bills', function (Blueprint $table): void {
            $table->dropColumn('returned_credit_amount');
        });

        Schema::table('trx_orders', function (Blueprint $table): void {
            $table->dropColumn('returned_credit_amount');
        });
    }
};

