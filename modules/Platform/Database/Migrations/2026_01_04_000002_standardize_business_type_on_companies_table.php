<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Platform\Enums\BusinessType;

/**
 * Standardizes companies.business_type with length 32, default 'hybrid', index, and idempotent backfill.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        /** Ensure the business_type column exists with string(32), default 'hybrid', and an index. */
        if (! Schema::hasColumn('companies', 'business_type')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->string('business_type', 32)
                    ->default(BusinessType::Hybrid->value)
                    ->index()
                    ->after('custom_domain');
            });
        } else {
            Schema::table('companies', function (Blueprint $table): void {
                $table->string('business_type', 32)
                    ->default(BusinessType::Hybrid->value)
                    ->change();
            });

            if (! Schema::hasIndex('companies', ['business_type'])) {
                Schema::table('companies', function (Blueprint $table): void {
                    $table->index('business_type');
                });
            }
        }

        /** Backfill known demo tenant slugs to their canonical BusinessType values idempotently. */
        $demoSlugMap = [
            'toko-maju' => BusinessType::Retail->value,
            'gaya-studio' => BusinessType::Retail->value,
            'kopi-nusantara' => BusinessType::Fnb->value,
            'kilat-laundry' => BusinessType::Laundry->value,
            'kost-harmoni' => BusinessType::Kost->value,
            'gym-sehat' => BusinessType::Gym->value,
            'bimbel-cerdas' => BusinessType::Bimbel->value,
            'prima-service' => BusinessType::Service->value,
            'sinergi-karya' => BusinessType::Office->value,
            'pt-sinergi-karya' => BusinessType::Office->value,
            'nusantara-group' => BusinessType::Hybrid->value,
        ];

        foreach ($demoSlugMap as $slug => $businessType) {
            DB::table('companies')
                ->where('slug', $slug)
                ->update(['business_type' => $businessType]);
        }

        /** Map legacy free-text business_type values to canonical BusinessType enum values. */
        $legacyTypeMap = [
            'property' => BusinessType::Kost->value,
            'education' => BusinessType::Bimbel->value,
            'corporate' => BusinessType::Office->value,
            'salon' => BusinessType::Retail->value,
            'enterprise' => BusinessType::Hybrid->value,
            'general' => BusinessType::Hybrid->value,
        ];

        foreach ($legacyTypeMap as $legacyValue => $canonicalValue) {
            DB::table('companies')
                ->where('business_type', $legacyValue)
                ->update(['business_type' => $canonicalValue]);
        }

        /** Safely normalize any remaining unrecognized values to 'hybrid' to preserve enum cast integrity. */
        DB::table('companies')
            ->where(function ($query): void {
                $query->whereNull('business_type')
                    ->orWhereNotIn('business_type', BusinessType::values());
            })
            ->update(['business_type' => BusinessType::Hybrid->value]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('companies', 'business_type')) {
            return;
        }

        if (Schema::hasIndex('companies', ['business_type'])) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->dropIndex(['business_type']);
            });
        }

        Schema::table('companies', function (Blueprint $table): void {
            $table->string('business_type')
                ->default('general')
                ->change();
        });
    }
};

