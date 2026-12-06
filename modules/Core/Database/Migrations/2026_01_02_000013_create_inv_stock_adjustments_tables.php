<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates inv_stock_adjustments and inv_stock_adjustment_items tables with strict DECIMAL(19, 4) precision.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inv_stock_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('core_branches')->restrictOnDelete();
            $table->string('adjustment_number', 64);
            $table->date('adjustment_date');
            $table->string('reason', 32);
            $table->text('notes')->nullable();
            $table->decimal('total_value_impact', 19, 4)->default('0.0000');
            $table->unsignedBigInteger('journal_entry_id')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'adjustment_number']);
            $table->index(['company_id', 'adjustment_date']);
        });

        Schema::create('inv_stock_adjustment_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_adjustment_id')->constrained('inv_stock_adjustments')->cascadeOnDelete();
            $table->foreignId('product_variant_id')->constrained('core_product_variants')->restrictOnDelete();
            $table->decimal('system_quantity', 19, 4);
            $table->decimal('counted_quantity', 19, 4);
            $table->decimal('quantity_delta', 19, 4);
            $table->decimal('unit_cost', 19, 4);
            $table->decimal('value_impact', 19, 4);
            $table->timestamps();

            $table->index(['stock_adjustment_id', 'product_variant_id'], 'inv_stock_adj_items_adj_variant_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inv_stock_adjustment_items');
        Schema::dropIfExists('inv_stock_adjustments');
    }
};

