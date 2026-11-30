<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the company_bank_accounts table storing tenant-owned manual bank transfer and static QRIS receiving methods.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('company_bank_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('type', 24)->default('bank_transfer');
            $table->string('label', 100);
            $table->string('bank_name', 100)->nullable();
            $table->string('account_number', 100)->nullable();
            $table->string('account_holder', 150);
            $table->string('qris_image_path', 255)->nullable();
            $table->string('qris_nmid', 100)->nullable();
            $table->text('instructions')->nullable();
            $table->foreignId('accounting_account_id')->nullable()->constrained('acc_accounts')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_primary')->default(false);
            $table->timestamps();

            $table->index(['company_id', 'type', 'is_active']);
            $table->index(['company_id', 'is_primary']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('company_bank_accounts');
    }
};

