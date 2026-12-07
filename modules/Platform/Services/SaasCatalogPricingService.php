<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Modules\Platform\Enums\PromoDiscountType;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasPromoCode;
use Modules\Platform\Support\LandingCmsCache;

/**
 * Single Source of Truth for SaaS bundle catalog, add-on module pricing, strikethrough promos, feature highlights, and public promo banners across /, /harga, and ActiveModulesPage.
 */
class SaasCatalogPricingService
{
    private const MONEY_SCALE = 4;

    private const CACHE_TTL_SECONDS = 3600;

    private const CACHE_KEY_BUNDLES = 'platform.catalog.bundles.v1';

    private const CACHE_KEY_MODULES = 'platform.catalog.modules.v1';

    private const CACHE_KEY_PROMO_BANNERS = 'platform.catalog.promo_banners.v1';

    /**
     * Return active SaaS bundles with bcmath normal/promo pricing, yearly savings, localized modules, and feature highlights.
     *
     * @return list<array<string, mixed>>
     */
    public function getActiveBundles(string $locale = 'id', bool $forLandingOnly = false): array
    {
        if (! Schema::hasTable('saas_bundles')) {
            return [];
        }

        $lang = $this->normalizeLocale($locale);
        $now = now();
        $rawBundles = $this->loadCachedBundleRows();
        $rawModules = $this->loadCachedModuleRows();

        $modulesById = [];
        foreach ($rawModules as $moduleRow) {
            $modulesById[(int) $moduleRow['id']] = $moduleRow;
        }

        $results = [];

        foreach ($rawBundles as $row) {
            if (! (bool) ($row['is_active'] ?? false)) {
                continue;
            }

            if ($forLandingOnly && ! (bool) ($row['show_on_landing'] ?? true)) {
                continue;
            }

            $results[] = $this->formatBundleRow($row, $modulesById, $lang, $now);
        }

        return $results;
    }

    /**
     * Compute single-source-of-truth pricing and localized metadata for a single SaasBundle instance.
     *
     * @return array<string, mixed>
     */
    public function resolveBundlePricing(SaasBundle $bundle, string $locale = 'id'): array
    {
        $lang = $this->normalizeLocale($locale);
        $now = now();
        $rawModules = $this->loadCachedModuleRows();
        $modulesById = [];

        foreach ($rawModules as $moduleRow) {
            $modulesById[(int) $moduleRow['id']] = $moduleRow;
        }

        return $this->formatBundleRow($this->serializeBundleModel($bundle), $modulesById, $lang, $now);
    }

    /**
     * Return active SaaS add-on modules with bcmath normal/promo monthly & yearly pricing and localized descriptions.
     *
     * @return list<array<string, mixed>>
     */
    public function getActiveModules(string $locale = 'id', bool $forLandingOnly = false): array
    {
        if (! Schema::hasTable('saas_modules')) {
            return [];
        }

        $lang = $this->normalizeLocale($locale);
        $now = now();
        $rawModules = $this->loadCachedModuleRows();

        $modulesBySlug = [];
        foreach ($rawModules as $moduleRow) {
            $modulesBySlug[(string) $moduleRow['slug']] = $moduleRow;
        }

        $results = [];

        foreach ($rawModules as $row) {
            if (! (bool) ($row['is_active'] ?? true)) {
                continue;
            }

            if ($forLandingOnly && ! (bool) ($row['show_on_landing'] ?? true)) {
                continue;
            }

            $results[] = $this->formatModuleRow($row, $modulesBySlug, $lang, $now);
        }

        return $results;
    }

    /**
     * Compute single-source-of-truth pricing and localized metadata for a single SaasModule instance.
     *
     * @return array<string, mixed>
     */
    public function resolveModulePricing(SaasModule $module, string $locale = 'id'): array
    {
        $lang = $this->normalizeLocale($locale);
        $now = now();
        $rawModules = $this->loadCachedModuleRows();
        $modulesBySlug = [];

        foreach ($rawModules as $moduleRow) {
            $modulesBySlug[(string) $moduleRow['slug']] = $moduleRow;
        }

        return $this->formatModuleRow($this->serializeModuleModel($module), $modulesBySlug, $lang, $now);
    }

    /**
     * Return currently active public promo code banners marked show_banner_on_pricing for /harga and ActiveModulesPage.
     *
     * @return list<array{
     *     id: int,
     *     code: string,
     *     name: string,
     *     description: string,
     *     discount_badge: string,
     *     ends_at_label: string|null,
     *     min_transaction_label: string|null
     * }>
     */
    public function getPublicPromoBanners(string $locale = 'id'): array
    {
        if (! Schema::hasTable('saas_promo_codes')) {
            return [];
        }

        $lang = $this->normalizeLocale($locale);
        $now = now();
        $rows = $this->loadCachedPromoBannerRows();
        $banners = [];

        foreach ($rows as $row) {
            if (! (bool) ($row['is_active'] ?? false) || ! (bool) ($row['show_banner_on_pricing'] ?? false)) {
                continue;
            }

            if (! $this->isWithinWindow($row['starts_at'] ?? null, $row['ends_at'] ?? null, $now)) {
                continue;
            }

            $maxTotalUses = $row['max_total_uses'] !== null ? (int) $row['max_total_uses'] : null;
            $usedCount = (int) ($row['used_count'] ?? 0);

            if ($maxTotalUses !== null && $usedCount >= $maxTotalUses) {
                continue;
            }

            $discountType = (string) ($row['discount_type'] ?? PromoDiscountType::Percentage->value);
            $discountValue = $this->normalizeDecimal((string) ($row['discount_value'] ?? '0'));
            $maxDiscount = $row['max_discount_amount'] !== null
                ? $this->normalizeDecimal((string) $row['max_discount_amount'])
                : null;
            $minTransaction = $this->normalizeDecimal((string) ($row['min_transaction_amount'] ?? '0'));

            if ($discountType === PromoDiscountType::Percentage->value) {
                $percentLabel = $this->stripTrailingZeros($discountValue);
                $discountBadge = $lang === 'en' ? "{$percentLabel}% OFF" : "Diskon {$percentLabel}%";
                if ($maxDiscount !== null && bccomp($maxDiscount, '0.0000', self::MONEY_SCALE) > 0) {
                    $maxFormatted = $this->formatRupiah($maxDiscount, $lang);
                    $discountBadge .= $lang === 'en' ? " (up to {$maxFormatted})" : " (maks. {$maxFormatted})";
                }
            } else {
                $fixedFormatted = $this->formatRupiah($discountValue, $lang);
                $discountBadge = $lang === 'en' ? "Save {$fixedFormatted}" : "Potongan {$fixedFormatted}";
            }

            $endsAtLabel = null;
            $validUntilShort = null;
            if (is_string($row['ends_at'] ?? null) && $row['ends_at'] !== '') {
                $endsAt = Carbon::parse($row['ends_at']);
                $formattedDate = $lang === 'en'
                    ? $endsAt->copy()->locale('en')->translatedFormat('M d, Y')
                    : $endsAt->copy()->locale('id')->translatedFormat('d M Y');
                $endsAtLabel = $lang === 'en' ? "Valid until {$formattedDate}" : "Berlaku s/d {$formattedDate}";
                $validUntilShort = $lang === 'en' ? "until {$formattedDate}" : "s/d {$formattedDate}";
            }

            $minTransactionLabel = bccomp($minTransaction, '0.0000', self::MONEY_SCALE) > 0
                ? ($lang === 'en'
                    ? 'Min. order '.$this->formatRupiah($minTransaction, $lang)
                    : 'Min. transaksi '.$this->formatRupiah($minTransaction, $lang))
                : null;

            $description = $this->pick(
                $lang,
                isset($row['description_id']) ? (string) $row['description_id'] : null,
                isset($row['description_en']) ? (string) $row['description_en'] : null,
            );

            $headline = $description !== '' ? $description : "{$discountBadge} — {$row['name']}";

            $banners[] = [
                'id' => (int) $row['id'],
                'code' => (string) $row['code'],
                'name' => (string) $row['name'],
                'headline' => $headline,
                'description' => $description !== '' ? $description : (string) $row['name'],
                'discount_badge' => $discountBadge,
                'ends_at_label' => $endsAtLabel,
                'valid_until_text' => $validUntilShort,
                'min_transaction_label' => $minTransactionLabel,
            ];
        }

        return $banners;
    }

    /**
     * Build a dynamic comparison matrix for /harga derived directly from bundle feature_highlights managed in /backoffice.
     *
     * @param  list<array<string, mixed>>  $bundles
     * @return array{
     *     columns: list<array{slug: string, name: string, is_popular: bool}>,
     *     rows: list<array{label: string, values: array<string, bool>}>
     * }
     */
    public function buildComparisonMatrixFromBundles(array $bundles): array
    {
        $columns = [];
        $featureMap = [];

        foreach ($bundles as $bundle) {
            $slug = (string) ($bundle['slug'] ?? '');
            if ($slug === '') {
                continue;
            }

            $columns[] = [
                'slug' => $slug,
                'name' => (string) ($bundle['name'] ?? $slug),
                'is_popular' => (bool) ($bundle['is_popular'] ?? false),
            ];

            foreach ($bundle['features'] ?? [] as $feature) {
                $label = trim((string) ($feature['label'] ?? ''));
                if ($label === '') {
                    continue;
                }

                $key = mb_strtolower($label);
                if (! isset($featureMap[$key])) {
                    $featureMap[$key] = [
                        'label' => $label,
                        'values' => [],
                    ];
                }

                $featureMap[$key]['values'][$slug] = (bool) ($feature['included'] ?? true);
            }
        }

        $rows = [];
        foreach ($featureMap as $entry) {
            $values = [];
            foreach ($columns as $col) {
                $values[$col['slug']] = (bool) ($entry['values'][$col['slug']] ?? false);
            }

            $rows[] = [
                'label' => $entry['label'],
                'values' => $values,
            ];
        }

        return [
            'columns' => $columns,
            'rows' => $rows,
        ];
    }

    /**
     * Format a decimal monetary string into Indonesian Rupiah using strict bcmath string arithmetic (zero float).
     */
    public function formatRupiah(string $decimalAmount, string $locale = 'id'): string
    {
        $normalized = $this->normalizeDecimal($decimalAmount);
        $isNegative = str_starts_with($normalized, '-');
        $absolute = ltrim($normalized, '+-');
        $roundedInteger = bcadd($absolute, '0.5', 0);
        $separator = $locale === 'en' ? ',' : '.';
        $grouped = $this->insertThousandsSeparator($roundedInteger, $separator);

        return ($isNegative ? '-Rp ' : 'Rp ').$grouped;
    }

    /**
     * Compute rounded integer savings percentage purely via bcmath.
     */
    public function calculateSavingsPercent(string $normalPrice, string $discountAmount): int
    {
        if (
            bccomp($normalPrice, '0.0000', self::MONEY_SCALE) <= 0
            || bccomp($discountAmount, '0.0000', self::MONEY_SCALE) <= 0
        ) {
            return 0;
        }

        $percentage = bcdiv(bcmul($discountAmount, '100', self::MONEY_SCALE), $normalPrice, self::MONEY_SCALE);

        return (int) bcadd($percentage, '0.5', 0);
    }

    /**
     * Flush all cached SaaS catalog and promo banner arrays immediately.
     */
    public function flushCache(): void
    {
        LandingCmsCache::flush();
    }

    /**
     * Format a single raw bundle row into the unified catalog payload with real-time promo evaluation.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int, array<string, mixed>>  $modulesById
     * @return array<string, mixed>
     */
    private function formatBundleRow(array $row, array $modulesById, string $lang, Carbon $now): array
    {
        $monthlyNormal = $this->normalizeDecimal((string) ($row['monthly_price'] ?? '0'));
        $rawYearly = $this->normalizeDecimal((string) ($row['yearly_price'] ?? $row['annual_price'] ?? '0'));
        $yearlyListPrice = bcmul($monthlyNormal, '12', self::MONEY_SCALE);
        $yearlyNormal = bccomp($rawYearly, '0.0000', self::MONEY_SCALE) > 0 ? $rawYearly : $yearlyListPrice;

        $inPromoWindow = $this->isWithinWindow($row['promo_starts_at'] ?? null, $row['promo_ends_at'] ?? null, $now);

        $promoMonthlyRaw = $row['promo_monthly_price'] !== null ? $this->normalizeDecimal((string) $row['promo_monthly_price']) : null;
        $hasActiveMonthlyPromo = $inPromoWindow
            && $promoMonthlyRaw !== null
            && bccomp($promoMonthlyRaw, '0.0000', self::MONEY_SCALE) >= 0
            && bccomp($promoMonthlyRaw, $monthlyNormal, self::MONEY_SCALE) < 0;

        $monthlyEffective = $hasActiveMonthlyPromo ? $promoMonthlyRaw : $monthlyNormal;
        $monthlyPromoDiscount = $hasActiveMonthlyPromo
            ? bcsub($monthlyNormal, $monthlyEffective, self::MONEY_SCALE)
            : '0.0000';

        $promoYearlyRaw = $row['promo_yearly_price'] !== null ? $this->normalizeDecimal((string) $row['promo_yearly_price']) : null;
        $hasActiveYearlyPromo = $inPromoWindow
            && $promoYearlyRaw !== null
            && bccomp($promoYearlyRaw, '0.0000', self::MONEY_SCALE) >= 0
            && bccomp($promoYearlyRaw, $yearlyNormal, self::MONEY_SCALE) < 0;

        $yearlyEffective = $hasActiveYearlyPromo ? $promoYearlyRaw : $yearlyNormal;
        $yearlyPromoDiscount = $hasActiveYearlyPromo
            ? bcsub($yearlyNormal, $yearlyEffective, self::MONEY_SCALE)
            : '0.0000';

        $yearlyMonthlyEquivalent = bcdiv($yearlyEffective, '12', self::MONEY_SCALE);
        $yearlySavingsAmount = bccomp($yearlyListPrice, $yearlyEffective, self::MONEY_SCALE) > 0
            ? bcsub($yearlyListPrice, $yearlyEffective, self::MONEY_SCALE)
            : '0.0000';
        $yearlySavingsPercent = $this->calculateSavingsPercent($yearlyListPrice, $yearlySavingsAmount);

        $moduleIds = is_array($row['module_ids'] ?? null)
            ? array_values(array_map('intval', array_filter($row['module_ids'], 'is_numeric')))
            : [];

        $localizedModules = [];
        foreach ($moduleIds as $moduleId) {
            if (! isset($modulesById[$moduleId])) {
                continue;
            }

            $mod = $modulesById[$moduleId];
            $localizedModules[] = $this->pick(
                $lang,
                isset($mod['name']) ? (string) $mod['name'] : null,
                isset($mod['name_en']) ? (string) $mod['name_en'] : null,
            );
        }

        $features = $this->resolveLocalizedFeatures($row['feature_highlights'] ?? null, $localizedModules, $lang);
        $featureLabels = array_values(array_map(
            static fn (array $item): string => (string) $item['label'],
            array_filter($features, static fn (array $item): bool => (bool) $item['included']),
        ));

        $name = $this->pick(
            $lang,
            isset($row['name']) ? (string) $row['name'] : null,
            isset($row['name_en']) ? (string) $row['name_en'] : null,
        );
        $description = $this->pick(
            $lang,
            isset($row['description_id']) ? (string) $row['description_id'] : null,
            isset($row['description_en']) ? (string) $row['description_en'] : null,
        );
        $badgeLabel = $this->pick(
            $lang,
            isset($row['badge_label_id']) ? (string) $row['badge_label_id'] : null,
            isset($row['badge_label_en']) ? (string) $row['badge_label_en'] : null,
        );
        $promoBadge = ($hasActiveMonthlyPromo || $hasActiveYearlyPromo)
            ? $this->pick(
                $lang,
                isset($row['promo_badge_id']) ? (string) $row['promo_badge_id'] : null,
                isset($row['promo_badge_en']) ? (string) $row['promo_badge_en'] : null,
            )
            : '';

        if (($hasActiveMonthlyPromo || $hasActiveYearlyPromo) && $promoBadge === '') {
            $promoBadge = $lang === 'en' ? 'Special Promo' : 'Harga Promo';
        }

        $isPopular = (bool) ($row['is_popular'] ?? false);
        if ($isPopular && $badgeLabel === '') {
            $badgeLabel = $lang === 'en' ? 'Most Popular' : 'Paling Populer';
        }

        $isFreeMonthly = bccomp($monthlyEffective, '0.0000', self::MONEY_SCALE) <= 0;
        $isFreeYearly = bccomp($yearlyEffective, '0.0000', self::MONEY_SCALE) <= 0;
        $freeLabel = $lang === 'en' ? 'Free' : 'Gratis';

        return [
            'id' => (int) $row['id'],
            'slug' => (string) $row['slug'],
            'name' => $name,
            'description' => $description,
            'is_popular' => $isPopular,
            'badge_label' => $badgeLabel !== '' ? $badgeLabel : null,
            'promo_badge' => $promoBadge !== '' ? $promoBadge : null,
            'has_active_monthly_promo' => $hasActiveMonthlyPromo,
            'has_active_yearly_promo' => $hasActiveYearlyPromo,
            'monthly_normal_price' => $monthlyNormal,
            'monthly_effective_price' => $monthlyEffective,
            'monthly_promo_discount' => $monthlyPromoDiscount,
            'monthly_normal_formatted' => $this->formatRupiah($monthlyNormal, $lang),
            'monthly_effective_formatted' => $isFreeMonthly ? $freeLabel : $this->formatRupiah($monthlyEffective, $lang),
            'yearly_list_price' => $yearlyListPrice,
            'yearly_normal_price' => $yearlyNormal,
            'yearly_effective_price' => $yearlyEffective,
            'yearly_promo_discount' => $yearlyPromoDiscount,
            'yearly_normal_formatted' => $this->formatRupiah($yearlyNormal, $lang),
            'yearly_effective_formatted' => $isFreeYearly ? $freeLabel : $this->formatRupiah($yearlyEffective, $lang),
            'yearly_monthly_equivalent' => $yearlyMonthlyEquivalent,
            'yearly_monthly_equivalent_formatted' => $this->formatRupiah($yearlyMonthlyEquivalent, $lang),
            'yearly_savings_amount' => $yearlySavingsAmount,
            'yearly_savings_formatted' => $this->formatRupiah($yearlySavingsAmount, $lang),
            'yearly_savings_percent' => $yearlySavingsPercent,
            'has_yearly_discount' => bccomp($yearlySavingsAmount, '0.0000', self::MONEY_SCALE) > 0,
            'is_free_monthly' => $isFreeMonthly,
            'is_free_yearly' => $isFreeYearly,
            'module_ids' => $moduleIds,
            'modules' => $localizedModules,
            'features' => $features,
            'feature_labels' => $featureLabels,
            'sort_order' => (int) ($row['sort_order'] ?? 0),
        ];
    }

    /**
     * Format a single raw module row into the unified add-on catalog payload with real-time promo evaluation.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, array<string, mixed>>  $modulesBySlug
     * @return array<string, mixed>
     */
    private function formatModuleRow(array $row, array $modulesBySlug, string $lang, Carbon $now): array
    {
        $monthlyNormal = $this->normalizeDecimal((string) ($row['monthly_price'] ?? '0'));
        $yearlyListPrice = bcmul($monthlyNormal, '12', self::MONEY_SCALE);
        $configuredYearly = $row['yearly_price'] !== null ? $this->normalizeDecimal((string) $row['yearly_price']) : null;
        $yearlyNormal = ($configuredYearly !== null && bccomp($configuredYearly, '0.0000', self::MONEY_SCALE) > 0)
            ? $configuredYearly
            : $yearlyListPrice;

        $inPromoWindow = $this->isWithinWindow($row['promo_starts_at'] ?? null, $row['promo_ends_at'] ?? null, $now);

        $promoMonthlyRaw = $row['promo_monthly_price'] !== null ? $this->normalizeDecimal((string) $row['promo_monthly_price']) : null;
        $hasActiveMonthlyPromo = $inPromoWindow
            && $promoMonthlyRaw !== null
            && bccomp($promoMonthlyRaw, '0.0000', self::MONEY_SCALE) >= 0
            && bccomp($promoMonthlyRaw, $monthlyNormal, self::MONEY_SCALE) < 0;

        $monthlyEffective = $hasActiveMonthlyPromo ? $promoMonthlyRaw : $monthlyNormal;
        $monthlyPromoDiscount = $hasActiveMonthlyPromo
            ? bcsub($monthlyNormal, $monthlyEffective, self::MONEY_SCALE)
            : '0.0000';

        $promoYearlyRaw = $row['promo_yearly_price'] !== null ? $this->normalizeDecimal((string) $row['promo_yearly_price']) : null;
        $hasActiveYearlyPromo = $inPromoWindow
            && $promoYearlyRaw !== null
            && bccomp($promoYearlyRaw, '0.0000', self::MONEY_SCALE) >= 0
            && bccomp($promoYearlyRaw, $yearlyNormal, self::MONEY_SCALE) < 0;

        $yearlyEffective = $hasActiveYearlyPromo ? $promoYearlyRaw : $yearlyNormal;
        $yearlyPromoDiscount = $hasActiveYearlyPromo
            ? bcsub($yearlyNormal, $yearlyEffective, self::MONEY_SCALE)
            : '0.0000';

        $yearlySavingsAmount = bccomp($yearlyListPrice, $yearlyEffective, self::MONEY_SCALE) > 0
            ? bcsub($yearlyListPrice, $yearlyEffective, self::MONEY_SCALE)
            : '0.0000';
        $yearlySavingsPercent = $this->calculateSavingsPercent($yearlyListPrice, $yearlySavingsAmount);

        $requiredSlugs = is_array($row['required_modules'] ?? null) ? $row['required_modules'] : [];
        $requiredNames = [];
        foreach ($requiredSlugs as $reqSlug) {
            $slugStr = (string) $reqSlug;
            if (isset($modulesBySlug[$slugStr])) {
                $dep = $modulesBySlug[$slugStr];
                $requiredNames[] = $this->pick(
                    $lang,
                    isset($dep['name']) ? (string) $dep['name'] : null,
                    isset($dep['name_en']) ? (string) $dep['name_en'] : null,
                );
            } else {
                $requiredNames[] = $slugStr;
            }
        }

        $name = $this->pick(
            $lang,
            isset($row['name']) ? (string) $row['name'] : null,
            isset($row['name_en']) ? (string) $row['name_en'] : null,
        );
        $description = $this->pick(
            $lang,
            isset($row['description_id']) ? (string) $row['description_id'] : null,
            isset($row['description_en']) ? (string) $row['description_en'] : null,
        );

        return [
            'id' => (int) $row['id'],
            'slug' => (string) $row['slug'],
            'name' => $name,
            'description' => $description,
            'badge_label' => $lang === 'en' ? 'Modular Add-On' : 'Modul Add-On',
            'has_active_monthly_promo' => $hasActiveMonthlyPromo,
            'has_active_yearly_promo' => $hasActiveYearlyPromo,
            'monthly_normal_price' => $monthlyNormal,
            'monthly_effective_price' => $monthlyEffective,
            'monthly_promo_discount' => $monthlyPromoDiscount,
            'monthly_normal_formatted' => $this->formatRupiah($monthlyNormal, $lang),
            'monthly_effective_formatted' => $this->formatRupiah($monthlyEffective, $lang),
            'yearly_list_price' => $yearlyListPrice,
            'yearly_normal_price' => $yearlyNormal,
            'yearly_effective_price' => $yearlyEffective,
            'yearly_promo_discount' => $yearlyPromoDiscount,
            'yearly_normal_formatted' => $this->formatRupiah($yearlyNormal, $lang),
            'yearly_effective_formatted' => $this->formatRupiah($yearlyEffective, $lang),
            'yearly_savings_amount' => $yearlySavingsAmount,
            'yearly_savings_formatted' => $this->formatRupiah($yearlySavingsAmount, $lang),
            'yearly_savings_percent' => $yearlySavingsPercent,
            'required_modules' => $requiredSlugs,
            'required_module_names' => $requiredNames,
            'sort_order' => (int) ($row['sort_order'] ?? 0),
        ];
    }

    /**
     * Resolve localized feature highlights from JSON configuration, falling back to module names when unconfigured.
     *
     * @param  mixed  $rawHighlights
     * @param  list<string>  $fallbackModules
     * @return list<array{label: string, included: bool}>
     */
    private function resolveLocalizedFeatures(mixed $rawHighlights, array $fallbackModules, string $lang): array
    {
        if (is_array($rawHighlights) && $rawHighlights !== []) {
            $normalized = [];

            foreach ($rawHighlights as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $label = $this->pick(
                    $lang,
                    isset($item['label_id']) ? (string) $item['label_id'] : null,
                    isset($item['label_en']) ? (string) $item['label_en'] : null,
                );

                if (trim($label) === '') {
                    continue;
                }

                $normalized[] = [
                    'label' => $label,
                    'included' => array_key_exists('included', $item) ? (bool) $item['included'] : true,
                ];
            }

            if ($normalized !== []) {
                return $normalized;
            }
        }

        $fallback = [];
        foreach ($fallbackModules as $moduleName) {
            $fallback[] = [
                'label' => $moduleName,
                'included' => true,
            ];
        }

        return $fallback;
    }

    /**
     * Load raw SaasBundle rows cached safely as plain arrays.
     *
     * @return list<array<string, mixed>>
     */
    private function loadCachedBundleRows(): array
    {
        return $this->rememberPlainArray(self::CACHE_KEY_BUNDLES, function (): array {
            return SaasBundle::query()
                ->orderBy('sort_order')
                ->orderBy('monthly_price')
                ->orderBy('id')
                ->get()
                ->map(fn (SaasBundle $bundle): array => $this->serializeBundleModel($bundle))
                ->values()
                ->all();
        });
    }

    /**
     * Load raw SaasModule rows cached safely as plain arrays.
     *
     * @return list<array<string, mixed>>
     */
    private function loadCachedModuleRows(): array
    {
        return $this->rememberPlainArray(self::CACHE_KEY_MODULES, function (): array {
            return SaasModule::query()
                ->orderBy('sort_order')
                ->orderBy('monthly_price')
                ->orderBy('id')
                ->get()
                ->map(fn (SaasModule $module): array => $this->serializeModuleModel($module))
                ->values()
                ->all();
        });
    }

    /**
     * Load raw banner-eligible SaasPromoCode rows cached safely as plain arrays.
     *
     * @return list<array<string, mixed>>
     */
    private function loadCachedPromoBannerRows(): array
    {
        return $this->rememberPlainArray(self::CACHE_KEY_PROMO_BANNERS, static function (): array {
            return SaasPromoCode::query()
                ->where('is_active', true)
                ->where('show_banner_on_pricing', true)
                ->orderBy('id')
                ->get()
                ->map(static fn (SaasPromoCode $promo): array => [
                    'id' => (int) $promo->getKey(),
                    'code' => (string) $promo->code,
                    'name' => (string) $promo->name,
                    'description_id' => $promo->description_id,
                    'description_en' => $promo->description_en,
                    'discount_type' => $promo->discount_type instanceof PromoDiscountType ? $promo->discount_type->value : (string) $promo->discount_type,
                    'discount_value' => (string) $promo->discount_value,
                    'max_discount_amount' => $promo->max_discount_amount !== null ? (string) $promo->max_discount_amount : null,
                    'min_transaction_amount' => (string) $promo->min_transaction_amount,
                    'max_total_uses' => $promo->max_total_uses,
                    'used_count' => (int) $promo->used_count,
                    'starts_at' => $promo->starts_at?->toIso8601String(),
                    'ends_at' => $promo->ends_at?->toIso8601String(),
                    'is_active' => (bool) $promo->is_active,
                    'show_banner_on_pricing' => (bool) $promo->show_banner_on_pricing,
                ])
                ->values()
                ->all();
        });
    }

    /**
     * Serialize a SaasBundle model into a cache-safe plain array.
     *
     * @return array<string, mixed>
     */
    private function serializeBundleModel(SaasBundle $bundle): array
    {
        return [
            'id' => (int) $bundle->getKey(),
            'slug' => (string) $bundle->slug,
            'name' => (string) $bundle->name,
            'name_en' => $bundle->name_en,
            'description_id' => $bundle->description_id,
            'description_en' => $bundle->description_en,
            'monthly_price' => (string) $bundle->monthly_price,
            'annual_price' => (string) $bundle->annual_price,
            'yearly_price' => (string) ($bundle->yearly_price ?? $bundle->annual_price),
            'promo_monthly_price' => $bundle->promo_monthly_price !== null ? (string) $bundle->promo_monthly_price : null,
            'promo_yearly_price' => $bundle->promo_yearly_price !== null ? (string) $bundle->promo_yearly_price : null,
            'promo_badge_id' => $bundle->promo_badge_id,
            'promo_badge_en' => $bundle->promo_badge_en,
            'promo_starts_at' => $bundle->promo_starts_at?->toIso8601String(),
            'promo_ends_at' => $bundle->promo_ends_at?->toIso8601String(),
            'is_popular' => (bool) $bundle->is_popular,
            'badge_label_id' => $bundle->badge_label_id,
            'badge_label_en' => $bundle->badge_label_en,
            'feature_highlights' => is_array($bundle->feature_highlights) ? $bundle->feature_highlights : [],
            'sort_order' => (int) ($bundle->sort_order ?? 0),
            'module_ids' => is_array($bundle->module_ids) ? $bundle->module_ids : [],
            'is_active' => (bool) $bundle->is_active,
            'show_on_landing' => (bool) ($bundle->show_on_landing ?? true),
        ];
    }

    /**
     * Serialize a SaasModule model into a cache-safe plain array.
     *
     * @return array<string, mixed>
     */
    private function serializeModuleModel(SaasModule $module): array
    {
        return [
            'id' => (int) $module->getKey(),
            'slug' => (string) $module->slug,
            'name' => (string) $module->name,
            'name_en' => $module->name_en,
            'description_id' => $module->description_id,
            'description_en' => $module->description_en,
            'monthly_price' => (string) $module->monthly_price,
            'yearly_price' => $module->yearly_price !== null ? (string) $module->yearly_price : null,
            'promo_monthly_price' => $module->promo_monthly_price !== null ? (string) $module->promo_monthly_price : null,
            'promo_yearly_price' => $module->promo_yearly_price !== null ? (string) $module->promo_yearly_price : null,
            'promo_starts_at' => $module->promo_starts_at?->toIso8601String(),
            'promo_ends_at' => $module->promo_ends_at?->toIso8601String(),
            'required_modules' => is_array($module->required_modules) ? $module->required_modules : [],
            'sort_order' => (int) ($module->sort_order ?? 0),
            'is_active' => (bool) ($module->is_active ?? true),
            'show_on_landing' => (bool) ($module->show_on_landing ?? true),
        ];
    }

    /**
     * Check whether the reference timestamp falls within the optional [startsAt, endsAt] window.
     */
    private function isWithinWindow(mixed $startsAt, mixed $endsAt, Carbon $now): bool
    {
        if (is_string($startsAt) && trim($startsAt) !== '') {
            if ($now->lt(Carbon::parse($startsAt))) {
                return false;
            }
        }

        if (is_string($endsAt) && trim($endsAt) !== '') {
            if ($now->gt(Carbon::parse($endsAt))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Remember a plain-array payload in cache safely under serializable_classes=false.
     *
     * @param  callable(): array<mixed>  $resolver
     * @return array<mixed>
     */
    private function rememberPlainArray(string $key, callable $resolver): array
    {
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        if ($cached !== null) {
            Cache::forget($key);
        }

        $fresh = $resolver();
        Cache::put($key, $fresh, self::CACHE_TTL_SECONDS);

        return $fresh;
    }

    /**
     * Normalize requested locale strictly to 'id' or 'en'.
     */
    private function normalizeLocale(string $locale): string
    {
        return strtolower(trim($locale)) === 'en' ? 'en' : 'id';
    }

    /**
     * Select localized text with fallback to the alternate language when empty.
     */
    private function pick(string $locale, ?string $idValue, ?string $enValue): string
    {
        $primary = $locale === 'en' ? $enValue : $idValue;
        $fallback = $locale === 'en' ? $idValue : $enValue;

        if (is_string($primary) && trim($primary) !== '') {
            return trim($primary);
        }

        return is_string($fallback) ? trim($fallback) : '';
    }

    /**
     * Normalize any numeric input string to DECIMAL(19, 4) safely without floating-point casts.
     */
    private function normalizeDecimal(string $value): string
    {
        $trimmed = trim($value);

        return is_numeric($trimmed) ? bcadd($trimmed, '0', self::MONEY_SCALE) : '0.0000';
    }

    /**
     * Strip insignificant trailing zeros from a decimal percentage label (e.g. '20.0000' -> '20').
     */
    private function stripTrailingZeros(string $decimal): string
    {
        $trimmed = rtrim(rtrim($decimal, '0'), '.');

        return $trimmed === '' ? '0' : $trimmed;
    }

    /**
     * Insert thousands separators into an integer digit string without casting to float.
     */
    private function insertThousandsSeparator(string $digits, string $separator): string
    {
        $clean = ltrim(preg_replace('/\D+/', '', $digits) ?? '', '0');

        if ($clean === '') {
            return '0';
        }

        $reversed = strrev($clean);
        $chunks = str_split($reversed, 3);

        return strrev(implode($separator, $chunks));
    }
}
