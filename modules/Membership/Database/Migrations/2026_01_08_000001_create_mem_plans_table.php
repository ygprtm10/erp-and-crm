<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the mem_plans table storing tenant gym and membership packages.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('mem_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained('core_product_variants')->nullOnDelete();
            $table->string('code', 50);
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->string('plan_type', 30);
            $table->unsignedInteger('duration_days')->nullable();
            $table->unsignedInteger('visit_quota')->nullable();
            $table->decimal('price', 19, 4);
            $table->boolean('allow_freeze')->default(false);
            $table->unsignedSmallInteger('max_freeze_days')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'code'], 'mem_plans_company_code_unique');
            $table->index(['company_id', 'product_variant_id'], 'mem_plans_company_variant_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mem_plans');
    }
};

