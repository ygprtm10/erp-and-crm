<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds dual-mode Snap and Core API QRIS/VA columns to saas_subscriptions.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('saas_subscriptions', function (Blueprint $table): void {
            if (! Schema::hasColumn('saas_subscriptions', 'payment_mode')) {
                $table->string('payment_mode', 20)->default('snap')->after('status');
            }

            if (! Schema::hasColumn('saas_subscriptions', 'payment_channel')) {
                $table->string('payment_channel', 30)->nullable()->after('payment_mode');
            }

            if (! Schema::hasColumn('saas_subscriptions', 'qris_string')) {
                $table->text('qris_string')->nullable()->after('payment_url');
            }

            if (! Schema::hasColumn('saas_subscriptions', 'qris_url')) {
                $table->text('qris_url')->nullable()->after('qris_string');
            }

            if (! Schema::hasColumn('saas_subscriptions', 'va_bank')) {
                $table->string('va_bank', 30)->nullable()->after('qris_url');
            }

            if (! Schema::hasColumn('saas_subscriptions', 'va_number')) {
                $table->string('va_number', 100)->nullable()->after('va_bank');
            }

            if (! Schema::hasColumn('saas_subscriptions', 'payment_expires_at')) {
                $table->dateTime('payment_expires_at')->nullable()->after('va_number');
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
                'payment_mode',
                'payment_channel',
                'qris_string',
                'qris_url',
                'va_bank',
                'va_number',
                'payment_expires_at',
            ], static fn (string $column): bool => Schema::hasColumn('saas_subscriptions', $column)));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};

