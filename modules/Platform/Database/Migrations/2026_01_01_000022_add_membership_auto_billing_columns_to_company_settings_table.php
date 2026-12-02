<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds tenant-level membership automatic renewal billing preferences to company_settings.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('company_settings', function (Blueprint $table): void {
            $table->boolean('membership_auto_billing_enabled')
                ->default(true)
                ->after('bpjs_jkk_rate');
            $table->unsignedSmallInteger('membership_renewal_days_before')
                ->default(7)
                ->after('membership_auto_billing_enabled');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('company_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'membership_auto_billing_enabled',
                'membership_renewal_days_before',
            ]);
        });
    }
};
