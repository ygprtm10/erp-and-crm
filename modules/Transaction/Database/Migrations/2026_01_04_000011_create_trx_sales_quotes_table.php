<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates tenant-scoped sales quotations and quotation line items tables without impacting inventory or ledgers.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('trx_sales_quotes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('core_branches')->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('crm_contacts')->nullOnDelete();
            $table->string('quote_number', 64);
            $table->date('quote_date');
            $table->date('valid_until')->nullable();
            $table->string('status', 32)->default('draft');
            $table->decimal('subtotal', 19, 4)->default(0);
            $table->decimal('discount_amount', 19, 4)->default(0);
            $table->decimal('tax_amount', 19, 4)->default(0);
            $table->decimal('grand_total', 19, 4)->default(0);
            $table->text('notes')->nullable();
            $table->text('terms')->nullable();
            $table->foreignId('converted_order_id')->nullable()->constrained('trx_orders')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'quote_number'], 'trx_sales_quotes_company_number_unique');
            $table->index(['company_id', 'status'], 'trx_sales_quotes_company_status_index');
        });

        Schema::create('trx_sales_quote_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_quote_id')->constrained('trx_sales_quotes')->cascadeOnDelete();
            $table->foreignId('product_variant_id')->constrained('core_product_variants')->cascadeOnDelete();
            $table->string('item_name', 255);
            $table->string('unit', 32);
            $table->decimal('quantity', 19, 4);
            $table->decimal('unit_price', 19, 4);
            $table->decimal('subtotal', 19, 4);
            $table->timestamps();

            $table->index('sales_quote_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('trx_sales_quote_items');
        Schema::dropIfExists('trx_sales_quotes');
    }
};

