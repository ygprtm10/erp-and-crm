<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Modules\Platform\Models\SaasModule;

/**
 * Idempotently seeds the inventory SaaS module on already-populated databases without requiring migrate:fresh.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('saas_modules')) {
            return;
        }

        /** Populate the inventory add-on automatically only when the module catalog is already seeded. */
        if (! SaasModule::query()->exists()) {
            return;
        }

        SaasModule::query()->firstOrCreate(
            ['slug' => 'inventory'],
            [
                'name' => 'Inventori & Stok',
                'monthly_price' => '79000.0000',
                'required_modules' => null,
            ],
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        /** Preserve existing catalog and tenant module references safely on rollback. */
    }
};

