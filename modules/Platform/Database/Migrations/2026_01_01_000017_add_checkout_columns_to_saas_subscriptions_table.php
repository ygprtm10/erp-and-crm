<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds Snap payment redirect URL and duration_months tracking to saas_subscriptions.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('saas_subscriptions', function (Blueprint $table): void {
            $table->unsignedSmallInteger('duration_months')->default(1)->after('amount');
            $table->string('payment_url', 500)->nullable()->after('midtrans_snap_token');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('saas_subscriptions', function (Blueprint $table): void {
            $table->dropColumn(['duration_months', 'payment_url']);
        });
    }
};

