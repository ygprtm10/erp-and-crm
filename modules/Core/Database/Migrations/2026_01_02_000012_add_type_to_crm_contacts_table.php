<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds indexed ContactType classification column to crm_contacts with safe backfill from existing boolean flags.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('crm_contacts', function (Blueprint $table): void {
            $table->string('type', 20)
                ->default('customer')
                ->after('address');

            $table->index(['company_id', 'type'], 'crm_contacts_company_type_index');
        });

        /** Backfill existing contacts accurately without losing legacy customer/vendor flags. */
        DB::table('crm_contacts')
            ->where('is_customer', true)
            ->where('is_vendor', true)
            ->update(['type' => 'both']);

        DB::table('crm_contacts')
            ->where('is_customer', false)
            ->where('is_vendor', true)
            ->update(['type' => 'supplier']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('crm_contacts', function (Blueprint $table): void {
            $table->dropIndex('crm_contacts_company_type_index');
            $table->dropColumn('type');
        });
    }
};

