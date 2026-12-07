<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds platform branding logo/favicon columns to landing_site_settings and company logo_path to companies.
 */
return new class extends Migration
{
    /**
     * Run the idempotent schema additions.
     */
    public function up(): void
    {
        if (Schema::hasTable('landing_site_settings')) {
            Schema::table('landing_site_settings', function (Blueprint $table): void {
                if (! Schema::hasColumn('landing_site_settings', 'logo_light_path')) {
                    $table->string('logo_light_path', 255)->nullable()->after('brand_name');
                }

                if (! Schema::hasColumn('landing_site_settings', 'logo_dark_path')) {
                    $table->string('logo_dark_path', 255)->nullable()->after('logo_light_path');
                }

                if (! Schema::hasColumn('landing_site_settings', 'favicon_path')) {
                    $table->string('favicon_path', 255)->nullable()->after('logo_dark_path');
                }
            });
        }

        if (Schema::hasTable('companies') && ! Schema::hasColumn('companies', 'logo_path')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->string('logo_path', 255)->nullable()->after('custom_domain');
            });
        }
    }

    /**
     * Reverse the schema additions safely.
     */
    public function down(): void
    {
        if (Schema::hasTable('landing_site_settings')) {
            Schema::table('landing_site_settings', function (Blueprint $table): void {
                $dropColumns = [];

                foreach (['logo_light_path', 'logo_dark_path', 'favicon_path'] as $column) {
                    if (Schema::hasColumn('landing_site_settings', $column)) {
                        $dropColumns[] = $column;
                    }
                }

                if ($dropColumns !== []) {
                    $table->dropColumn($dropColumns);
                }
            });
        }

        if (Schema::hasTable('companies') && Schema::hasColumn('companies', 'logo_path')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->dropColumn('logo_path');
            });
        }
    }
};
