<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates tenant-scoped Purchasing / Accounts Payable tables (PO, Purchase Bills, and Supplier Payments) using DECIMAL(19, 4).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('trx_purchase_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('core_branches')->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('crm_contacts')->cascadeOnDelete();
            $table->string('po_number', 64);
            $table->date('po_date');
            $table->date('expected_date')->nullable();
            $table->string('status', 24)->default('draft');
            $table->decimal('subtotal', 19, 4)->default(0);
            $table->decimal('discount_amount', 19, 4)->default(0);
            $table->decimal('tax_amount', 19, 4)->default(0);
            $table->decimal('grand_total', 19, 4)->default(0);
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('converted_bill_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'po_number'], 'trx_purchase_orders_company_number_unique');
            $table->index(['company_id', 'status'], 'trx_purchase_orders_company_status_index');
        });

        Schema::create('trx_purchase_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('trx_purchase_orders')->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained('core_product_variants')->nullOnDelete();
            $table->string('item_name', 255);
            $table->string('unit', 32)->default('pcs');
            $table->decimal('quantity', 19, 4);
            $table->decimal('unit_cost', 19, 4);
            $table->decimal('subtotal', 19, 4);
            $table->timestamps();

            $table->index('purchase_order_id');
        });

        Schema::create('trx_purchase_bills', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('core_branches')->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('crm_contacts')->cascadeOnDelete();
            $table->foreignId('purchase_order_id')->nullable()->constrained('trx_purchase_orders')->nullOnDelete();
            $table->string('bill_number', 64);
            $table->string('supplier_invoice_number', 100)->nullable();
            $table->date('bill_date');
            $table->date('due_date');
            $table->string('status', 24)->default('unpaid');
            $table->decimal('subtotal', 19, 4)->default(0);
            $table->decimal('discount_amount', 19, 4)->default(0);
            $table->decimal('tax_amount', 19, 4)->default(0);
            $table->decimal('grand_total', 19, 4)->default(0);
            $table->decimal('paid_amount', 19, 4)->default(0);
            $table->foreignId('expense_account_id')->nullable()->constrained('acc_accounts')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'bill_number'], 'trx_purchase_bills_company_number_unique');
            $table->index(['company_id', 'status', 'due_date'], 'trx_purchase_bills_company_status_due_index');
        });

        Schema::table('trx_purchase_orders', function (Blueprint $table): void {
            $table->foreign('converted_bill_id', 'trx_po_converted_bill_fk')
                ->references('id')
                ->on('trx_purchase_bills')
                ->nullOnDelete();
        });

        Schema::create('trx_purchase_bill_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_bill_id')->constrained('trx_purchase_bills')->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained('core_product_variants')->nullOnDelete();
            $table->string('item_name', 255);
            $table->string('unit', 32)->default('pcs');
            $table->decimal('quantity', 19, 4);
            $table->decimal('unit_cost', 19, 4);
            $table->decimal('subtotal', 19, 4);
            $table->timestamps();

            $table->index('purchase_bill_id');
        });

        Schema::create('trx_purchase_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('purchase_bill_id')->constrained('trx_purchase_bills')->cascadeOnDelete();
            $table->string('payment_number', 64);
            $table->date('payment_date');
            $table->decimal('amount', 19, 4);
            $table->foreignId('payment_account_id')->nullable()->constrained('acc_accounts')->nullOnDelete();
            $table->string('payment_method', 32)->default('bank_transfer');
            $table->string('reference_number', 100)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'payment_number'], 'trx_purchase_payments_company_number_unique');
            $table->index(['company_id', 'purchase_bill_id'], 'trx_purchase_payments_company_bill_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('trx_purchase_payments');
        Schema::dropIfExists('trx_purchase_bill_items');

        Schema::table('trx_purchase_orders', function (Blueprint $table): void {
            $table->dropForeign('trx_po_converted_bill_fk');
        });

        Schema::dropIfExists('trx_purchase_bills');
        Schema::dropIfExists('trx_purchase_order_items');
        Schema::dropIfExists('trx_purchase_orders');
    }
};

