<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Platform\Enums\PromoDiscountType;
use Modules\Platform\Models\PlatformAuditLog;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasPromoCode;
use Modules\Platform\Services\PlatformAuditLogService;
use Modules\Platform\Services\SaasCatalogPricingService;
use Modules\Platform\View\Components\Landing\PromoAnnouncementBar;
use Tests\TestCase;

/**
 * Unit tests verifying SaasCatalogPricingService bcmath calculations, promo windows, and PlatformAuditLogService sanitization.
 */
class SaasCatalogAndPromoServicesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Carbon test clock after each test.
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Ensure SaasCatalogPricingService formats Rupiah via bcmath, activates promos strictly inside [starts_at, ends_at], and computes exact yearly savings.
     */
    public function test_catalog_pricing_service_computes_bcmath_promo_windows_and_savings_accurately(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00', 'Asia/Jakarta'));

        $module = SaasModule::query()->create([
            'slug' => 'accounting',
            'name' => 'Akuntansi',
            'name_en' => 'Accounting',
            'monthly_price' => '100000.0000',
            'yearly_price' => null,
            'promo_monthly_price' => '80000.0000',
            'promo_starts_at' => now()->subDay(),
            'promo_ends_at' => now()->addDay(),
            'is_active' => true,
            'show_on_landing' => true,
        ]);

        $bundle = SaasBundle::query()->create([
            'slug' => 'pro',
            'name' => 'Pro',
            'name_en' => 'Pro Plan',
            'monthly_price' => '200000.0000',
            'yearly_price' => '2000000.0000',
            'promo_monthly_price' => '150000.0000',
            'promo_yearly_price' => '1600000.0000',
            'promo_badge_id' => 'Hemat Akhir Tahun',
            'promo_badge_en' => 'Year-End Sale',
            'promo_starts_at' => now()->subHour(),
            'promo_ends_at' => now()->addHour(),
            'module_ids' => [$module->getKey()],
            'feature_highlights' => [
                ['label_id' => 'Laporan Keuangan', 'label_en' => 'Financial Reports', 'included' => true],
                ['label_id' => 'Kasir POS', 'label_en' => 'POS Cashier', 'included' => false],
            ],
            'is_active' => true,
            'show_on_landing' => true,
        ]);

        $service = app(SaasCatalogPricingService::class);

        /** Active promo window: promo prices take effect with exact bcmath savings. */
        $idPricing = $service->resolveBundlePricing($bundle, 'id');
        $this->assertTrue($idPricing['has_active_monthly_promo']);
        $this->assertTrue($idPricing['has_active_yearly_promo']);
        $this->assertSame('150000.0000', $idPricing['monthly_effective_price']);
        $this->assertSame('50000.0000', $idPricing['monthly_promo_discount']);
        $this->assertSame('1600000.0000', $idPricing['yearly_effective_price']);
        $this->assertSame('400000.0000', $idPricing['yearly_promo_discount']);
        $this->assertSame('800000.0000', $idPricing['yearly_savings_amount']);
        $this->assertSame(33, $idPricing['yearly_savings_percent']);
        $this->assertSame('Hemat Akhir Tahun', $idPricing['promo_badge']);
        $this->assertSame('Rp 150.000', $idPricing['monthly_effective_formatted']);

        $enPricing = $service->resolveBundlePricing($bundle, 'en');
        $this->assertSame('Pro Plan', $enPricing['name']);
        $this->assertSame('Year-End Sale', $enPricing['promo_badge']);
        $this->assertSame('Financial Reports', $enPricing['features'][0]['label']);
        $this->assertTrue($enPricing['features'][0]['included']);
        $this->assertFalse($enPricing['features'][1]['included']);

        /** Module yearly_price null automatically computes 12 * monthly_price = 1,200,000.0000. */
        $modPricing = $service->resolveModulePricing($module, 'id');
        $this->assertTrue($modPricing['has_active_monthly_promo']);
        $this->assertSame('80000.0000', $modPricing['monthly_effective_price']);
        $this->assertSame('1200000.0000', $modPricing['yearly_normal_price']);

        /** After promo_ends_at, both bundle and module immediately revert to normal pricing. */
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00', 'Asia/Jakarta'));
        $expiredBundle = $service->resolveBundlePricing($bundle, 'id');
        $this->assertFalse($expiredBundle['has_active_monthly_promo']);
        $this->assertFalse($expiredBundle['has_active_yearly_promo']);
        $this->assertSame('200000.0000', $expiredBundle['monthly_effective_price']);
        $this->assertSame('2000000.0000', $expiredBundle['yearly_effective_price']);
        $this->assertNull($expiredBundle['promo_badge']);
    }

    /**
     * Ensure PlatformAuditLogService strips forbidden secret keys (server_key, password, token) before storing metadata.
     */
    public function test_platform_audit_log_service_sanitizes_sensitive_keys(): void
    {
        $log = app(PlatformAuditLogService::class)->record(
            action: 'payment_settings.updated',
            summary: 'Updated payment gateway configuration',
            metadata: [
                'is_production' => false,
                'server_key' => 'SB-Mid-server-super-secret',
                'nested' => [
                    'password' => 'secret123',
                    'safe_key' => 'ok',
                ],
            ],
        );

        $this->assertInstanceOf(PlatformAuditLog::class, $log);
        $this->assertArrayNotHasKey('server_key', $log->metadata ?? []);
        $this->assertArrayNotHasKey('password', $log->metadata['nested'] ?? []);
        $this->assertSame('ok', $log->metadata['nested']['safe_key'] ?? null);
    }

    /**
     * Ensure getPublicPromoBanners formats localized headlines and validity dates while excluding hidden, inactive, expired, and exhausted promos.
     */
    public function test_get_public_promo_banners_formats_localized_entries_and_filters_ineligible_promos(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00', 'Asia/Jakarta'));

        /** Active visible promo with localized descriptions and end date. */
        SaasPromoCode::query()->create([
            'code' => 'HEMAT20',
            'name' => 'Promo Hemat 20%',
            'description_id' => 'Diskon 20% (maks. Rp 200.000) khusus Paket Pro & Elite',
            'description_en' => '20% off (up to Rp 200,000) for Pro & Elite plans',
            'discount_type' => PromoDiscountType::Percentage,
            'discount_value' => '20.0000',
            'max_discount_amount' => '200000.0000',
            'starts_at' => now()->subDay(),
            'ends_at' => Carbon::parse('2027-06-07 23:59:59', 'Asia/Jakarta'),
            'is_active' => true,
            'show_banner_on_pricing' => true,
        ]);

        /** Ineligible promos: hidden, expired, and exhausted quota. */
        SaasPromoCode::query()->create([
            'code' => 'HIDDEN10',
            'name' => 'Hidden Promo',
            'discount_type' => PromoDiscountType::Fixed,
            'discount_value' => '10000.0000',
            'is_active' => true,
            'show_banner_on_pricing' => false,
        ]);

        SaasPromoCode::query()->create([
            'code' => 'EXPIRED20',
            'name' => 'Expired Promo',
            'discount_type' => PromoDiscountType::Fixed,
            'discount_value' => '20000.0000',
            'ends_at' => now()->subMinute(),
            'is_active' => true,
            'show_banner_on_pricing' => true,
        ]);

        SaasPromoCode::query()->create([
            'code' => 'FULLQUOTA',
            'name' => 'Exhausted Quota Promo',
            'discount_type' => PromoDiscountType::Fixed,
            'discount_value' => '25000.0000',
            'max_total_uses' => 5,
            'used_count' => 5,
            'is_active' => true,
            'show_banner_on_pricing' => true,
        ]);

        $service = app(SaasCatalogPricingService::class);
        $service->flushCache();

        $idBanners = $service->getPublicPromoBanners('id');
        $this->assertCount(1, $idBanners);
        $this->assertSame('HEMAT20', $idBanners[0]['code']);
        $this->assertSame('Diskon 20% (maks. Rp 200.000) khusus Paket Pro & Elite', $idBanners[0]['headline']);
        $this->assertSame('s/d 07 Jun 2027', $idBanners[0]['valid_until_text']);

        $enBanners = $service->getPublicPromoBanners('en');
        $this->assertCount(1, $enBanners);
        $this->assertSame('20% off (up to Rp 200,000) for Pro & Elite plans', $enBanners[0]['headline']);
        $this->assertSame('until Jun 07, 2027', $enBanners[0]['valid_until_text']);
    }

    /**
     * Ensure PromoAnnouncementBar computes empty, single, multi-promo flags, and deterministic dismiss signatures.
     */
    public function test_promo_announcement_bar_component_computes_visibility_flags_and_dismiss_signature(): void
    {
        $emptyBar = new PromoAnnouncementBar([]);
        $this->assertFalse($emptyBar->hasPromos);
        $this->assertFalse($emptyBar->hasMultiple);
        $this->assertSame(0, $emptyBar->promoCount);
        $this->assertSame('', $emptyBar->dismissSignature);

        $singleBar = new PromoAnnouncementBar([
            ['code' => 'HEMAT20', 'headline' => 'Diskon 20%', 'valid_until_text' => null, 'cta_url' => '/harga'],
        ]);
        $this->assertTrue($singleBar->hasPromos);
        $this->assertFalse($singleBar->hasMultiple);
        $this->assertSame(1, $singleBar->promoCount);
        $this->assertSame('HEMAT20', $singleBar->dismissSignature);

        $multiBar = new PromoAnnouncementBar([
            ['code' => 'HEMAT20', 'headline' => 'Diskon 20%', 'valid_until_text' => null, 'cta_url' => '/harga'],
            ['code' => 'BONUS50K', 'headline' => 'Potongan Rp 50.000', 'valid_until_text' => 's/d 07 Jun 2027', 'cta_url' => '/harga'],
        ], showPricingCta: false);
        $this->assertTrue($multiBar->hasPromos);
        $this->assertTrue($multiBar->hasMultiple);
        $this->assertSame(2, $multiBar->promoCount);
        $this->assertFalse($multiBar->showPricingCta);
        $this->assertSame('BONUS50K,HEMAT20', $multiBar->dismissSignature);
        $this->assertNotSame($singleBar->dismissSignature, $multiBar->dismissSignature);
    }
}
