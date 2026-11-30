<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds Snap redirect URL, Snap token, QRIS payload string, and expiry timestamp to trx_payments.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('trx_payments', function (Blueprint $table): void {
            $table->text('payment_url')->nullable()->after('gateway_reference');
            $table->string('snap_token', 255)->nullable()->after('payment_url');
            $table->text('qris_string')->nullable()->after('snap_token');
            $table->dateTime('expires_at')->nullable()->after('qris_string');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('trx_payments', function (Blueprint $table): void {
            $table->dropColumn(['payment_url', 'snap_token', 'qris_string', 'expires_at']);
        });
    }
};

