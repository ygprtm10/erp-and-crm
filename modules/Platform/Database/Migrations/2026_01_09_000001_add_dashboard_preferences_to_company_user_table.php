<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds nullable JSON dashboard widget visibility preferences per user per tenant company.
 */
return new class extends Migration
{
    /**
     * Add the dashboard_preferences column to company_user idempotently.
     */
    public function up(): void
    {
        if (! Schema::hasTable('company_user') || Schema::hasColumn('company_user', 'dashboard_preferences')) {
            return;
        }

        Schema::table('company_user', static function (Blueprint $table): void {
            $table->json('dashboard_preferences')->nullable()->after('is_owner');
        });
    }

    /**
     * Drop the dashboard_preferences column from company_user when rolling back.
     */
    public function down(): void
    {
        if (! Schema::hasTable('company_user') || ! Schema::hasColumn('company_user', 'dashboard_preferences')) {
            return;
        }

        Schema::table('company_user', static function (Blueprint $table): void {
            $table->dropColumn('dashboard_preferences');
        });
    }
};
