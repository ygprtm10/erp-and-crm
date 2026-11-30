<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds dual-mode Snap and Core API QRIS/VA tracking columns to trx_payments.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('trx_payments', function (Blueprint $table): void {
            if (! Schema::hasColumn('trx_payments', 'payment_mode')) {
                $table->string('payment_mode', 20)->nullable()->after('gateway_mode');
            }

            if (! Schema::hasColumn('trx_payments', 'payment_channel')) {
                $table->string('payment_channel', 30)->nullable()->after('payment_mode');
            }

            if (! Schema::hasColumn('trx_payments', 'qris_url')) {
                $table->text('qris_url')->nullable()->after('qris_string');
            }

            if (! Schema::hasColumn('trx_payments', 'va_bank')) {
                $table->string('va_bank', 30)->nullable()->after('qris_url');
            }

            if (! Schema::hasColumn('trx_payments', 'va_number')) {
                $table->string('va_number', 100)->nullable()->after('va_bank');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('trx_payments', function (Blueprint $table): void {
            $columns = array_values(array_filter([
                'payment_mode',
                'payment_channel',
                'qris_url',
                'va_bank',
                'va_number',
            ], static fn (string $column): bool => Schema::hasColumn('trx_payments', $column)));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};

