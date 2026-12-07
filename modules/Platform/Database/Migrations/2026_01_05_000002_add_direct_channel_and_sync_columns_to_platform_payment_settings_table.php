<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds unified Direct-to-Channel Midtrans Platform billing columns (is_active, is_production, enabled_channels, payment_expiry_minutes) to platform_payment_settings.
 */
return new class extends Migration
{
    /**
     * Default Direct-to-Channel Midtrans payment channels enabled for Platform SaaS billing (SUB-...).
     *
     * @var list<string>
     */
    private const DEFAULT_ENABLED_CHANNELS = [
        'qris',
        'bca_va',
        'bni_va',
        'bri_va',
        'echannel',
        'permata_va',
        'gopay',
        'shopeepay',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('platform_payment_settings', function (Blueprint $table): void {
            if (! Schema::hasColumn('platform_payment_settings', 'is_active')) {
                $table->boolean('is_active')->default(false)->after('is_enabled');
            }

            if (! Schema::hasColumn('platform_payment_settings', 'is_production')) {
                $table->boolean('is_production')->default(false)->after('environment');
            }

            if (! Schema::hasColumn('platform_payment_settings', 'enabled_channels')) {
                $table->json('enabled_channels')->nullable()->after('enabled_core_channels');
            }

            if (! Schema::hasColumn('platform_payment_settings', 'payment_expiry_minutes')) {
                $table->unsignedSmallInteger('payment_expiry_minutes')->default(15)->after('enabled_channels');
            }
        });

        /** Backfill existing singleton row so is_active, is_production, and default enabled_channels mirror prior settings cleanly. */
        $rows = DB::table('platform_payment_settings')->get();

        foreach ($rows as $row) {
            $updates = [
                'is_active' => (bool) ($row->is_enabled ?? false),
                'is_production' => strtolower((string) ($row->environment ?? 'sandbox')) === 'production',
            ];

            if ($row->enabled_channels === null) {
                $updates['enabled_channels'] = json_encode(self::DEFAULT_ENABLED_CHANNELS);
            }

            if ($row->payment_expiry_minutes === null || (int) $row->payment_expiry_minutes < 5) {
                $updates['payment_expiry_minutes'] = 15;
            }

            DB::table('platform_payment_settings')
                ->where('id', $row->id)
                ->update($updates);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('platform_payment_settings', function (Blueprint $table): void {
            $columns = array_values(array_filter([
                'is_active',
                'is_production',
                'enabled_channels',
                'payment_expiry_minutes',
            ], static fn (string $column): bool => Schema::hasColumn('platform_payment_settings', $column)));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
