<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add midtrans_expiry_minutes to company_settings.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('company_settings', 'midtrans_expiry_minutes')) {
            Schema::table('company_settings', function (Blueprint $table): void {
                $table->unsignedSmallInteger('midtrans_expiry_minutes')
                    ->default(15)
                    ->after('midtrans_enabled_core_channels');
            });
        }
    }

    /**
     * Remove midtrans_expiry_minutes from company_settings.
     */
    public function down(): void
    {
        if (Schema::hasColumn('company_settings', 'midtrans_expiry_minutes')) {
            Schema::table('company_settings', function (Blueprint $table): void {
                $table->dropColumn('midtrans_expiry_minutes');
            });
        }
    }
};

