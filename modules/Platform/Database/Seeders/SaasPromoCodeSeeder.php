<?php

declare(strict_types=1);

namespace Modules\Platform\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Platform\Enums\PromoApplicableTarget;
use Modules\Platform\Enums\PromoDiscountType;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasPromoCode;

/**
 * Seeds sample active SaaS subscription promo codes (HEMAT20 and DISKON50K) idempotently.
 */
class SaasPromoCodeSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $proAndEliteIds = SaasBundle::query()
            ->whereIn('slug', ['pro', 'elite'])
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        SaasPromoCode::query()->updateOrCreate(
            ['code' => 'HEMAT20'],
            [
                'name' => 'Promo Upgrade Hemat 20%',
                'description_id' => 'Diskon 20% (maks. Rp 200.000) khusus untuk berlangganan Paket Pro & Elite.',
                'description_en' => '20% off (up to Rp 200,000) exclusively for Pro & Elite subscription bundles.',
                'discount_type' => PromoDiscountType::Percentage,
                'discount_value' => '20.0000',
                'max_discount_amount' => '200000.0000',
                'min_transaction_amount' => '0.0000',
                'applicable_target' => PromoApplicableTarget::Bundle,
                'applicable_bundle_ids' => $proAndEliteIds !== [] ? $proAndEliteIds : null,
                'applicable_cycles' => null,
                'max_total_uses' => 500,
                'max_uses_per_company' => 1,
                'starts_at' => now()->subDays(1),
                'ends_at' => now()->addMonths(6),
                'is_active' => true,
                'show_banner_on_pricing' => true,
            ],
        );

        SaasPromoCode::query()->updateOrCreate(
            ['code' => 'DISKON50K'],
            [
                'name' => 'Potongan Langsung Rp 50.000',
                'description_id' => 'Potongan langsung Rp 50.000 untuk transaksi langganan minimal Rp 150.000.',
                'description_en' => 'Instant Rp 50,000 off on subscription orders of at least Rp 150,000.',
                'discount_type' => PromoDiscountType::Fixed,
                'discount_value' => '50000.0000',
                'max_discount_amount' => null,
                'min_transaction_amount' => '150000.0000',
                'applicable_target' => PromoApplicableTarget::All,
                'applicable_bundle_ids' => null,
                'applicable_cycles' => null,
                'max_total_uses' => 500,
                'max_uses_per_company' => 2,
                'starts_at' => now()->subDays(1),
                'ends_at' => now()->addMonths(6),
                'is_active' => true,
                'show_banner_on_pricing' => false,
            ],
        );
    }
}
