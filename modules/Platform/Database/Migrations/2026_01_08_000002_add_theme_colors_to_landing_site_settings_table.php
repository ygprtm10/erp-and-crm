<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds dual primary theme color columns (app/landing and backoffice) to landing_site_settings idempotently.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('landing_site_settings')) {
            return;
        }

        Schema::table('landing_site_settings', function (Blueprint $table): void {
            if (! Schema::hasColumn('landing_site_settings', 'app_primary_color')) {
                $table->string('app_primary_color', 20)->default('#2563EB')->after('brand_name');
            }

            if (! Schema::hasColumn('landing_site_settings', 'backoffice_primary_color')) {
                $table->string('backoffice_primary_color', 20)->default('#D97706')->after('app_primary_color');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('landing_site_settings')) {
            return;
        }

        Schema::table('landing_site_settings', function (Blueprint $table): void {
            if (Schema::hasColumn('landing_site_settings', 'backoffice_primary_color')) {
                $table->dropColumn('backoffice_primary_color');
            }

            if (Schema::hasColumn('landing_site_settings', 'app_primary_color')) {
                $table->dropColumn('app_primary_color');
            }
        });
    }
};
