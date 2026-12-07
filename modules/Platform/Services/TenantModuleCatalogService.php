<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use App\Models\Company;
use Illuminate\Support\Carbon;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasSubscription;

/**
 * Prepares pre-formatted module entitlements, bundle catalog, add-on items, and subscription history for tenant UIs.
 */
class TenantModuleCatalogService
{
    private const MONEY_SCALE = 4;

    /**
     * Inject PaymentGatewayResolver and the single-source-of-truth SaasCatalogPricingService.
     */
    public function __construct(
        private readonly PaymentGatewayResolver $paymentGatewayResolver,
        private readonly SaasCatalogPricingService $catalogPricingService,
    ) {}
    /**
     * Build pre-formatted owned modules, available add-ons, active bundles, and subscription history for the company.
     *
     * @return array{
     *     owned: list<array{
     *         module_id: int,
     *         name: string,
     *         slug: string,
     *         status_label: string,
     *         status_color: string,
     *         expires_at_label: string,
     *         formatted_monthly_price: string
     *     }>,
     *     available_addons: list<array{
     *         module_id: int,
     *         name: string,
     *         slug: string,
     *         formatted_monthly_price: string,
     *         required_modules_text: string
     *     }>,
     *     bundles: list<array{
     *         id: int,
     *         slug: string,
     *         name: string,
     *         formatted_monthly_price: string,
     *         formatted_annual_price: string,
     *         module_names_text: string,
     *         module_count: int
     *     }>,
     *     subscriptions: list<array{
     *         id: int,
     *         order_number: string,
     *         item_label: string,
     *         duration_label: string,
     *         formatted_amount: string,
     *         status_label: string,
     *         status_color: string,
     *         is_pending: bool,
     *         payment_mode: string,
     *         payment_channel_label: string,
     *         has_instructions: bool,
     *         payment_url: string|null,
     *         created_at_label: string
     *     }>
     * }
     */
    public function getCatalogForCompany(Company $company): array
    {
        $ownedRecords = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->with('module')
            ->get();

        $ownedModuleIds = $ownedRecords->pluck('module_id')->all();

        $owned = $ownedRecords
            ->filter(static fn (CompanyModule $entitlement): bool => $entitlement->module instanceof SaasModule)
            ->map(function (CompanyModule $entitlement): array {
                $isExpiredByDate = $entitlement->expires_at !== null && $entitlement->expires_at->isPast();
                $effectiveStatus = match (true) {
                    $isExpiredByDate => CompanyModuleStatus::Expired,
                    ! $entitlement->is_active => CompanyModuleStatus::Inactive,
                    $entitlement->is_trial => CompanyModuleStatus::Trial,
                    default => $entitlement->status,
                };

                return [
                    'module_id' => (int) $entitlement->module_id,
                    'name' => $entitlement->module->name,
                    'slug' => $entitlement->module->slug,
                    'status_label' => $this->resolveStatusLabel($effectiveStatus),
                    'status_color' => $this->resolveStatusColor($effectiveStatus),
                    'expires_at_label' => $entitlement->expires_at !== null
                        ? $entitlement->expires_at->format('d M Y')
                        : 'Lifetime',
                    'formatted_monthly_price' => $this->formatRupiah((string) $entitlement->module->monthly_price),
                ];
            })
            ->values()
            ->all();

        $allModules = SaasModule::query()
            ->orderBy('name')
            ->get();

        $moduleNamesBySlug = $allModules->pluck('name', 'slug');
        $moduleNamesById = $allModules->pluck('name', 'id');

        $availableAddons = $allModules
            ->reject(static fn (SaasModule $module): bool => in_array($module->getKey(), $ownedModuleIds, true))
            ->map(function (SaasModule $module) use ($moduleNamesBySlug): array {
                $requiredSlugs = is_array($module->required_modules) ? $module->required_modules : [];
                $requiredNames = array_map(
                    static fn (string $slug): string => (string) ($moduleNamesBySlug->get($slug) ?? $slug),
                    $requiredSlugs,
                );

                return [
                    'module_id' => (int) $module->getKey(),
                    'name' => $module->name,
                    'slug' => $module->slug,
                    'formatted_monthly_price' => $this->formatRupiah((string) $module->monthly_price),
                    'required_modules_text' => $requiredNames !== []
                        ? 'Requires: '.implode(', ', $requiredNames)
                        : 'Standalone add-on',
                ];
            })
            ->values()
            ->all();

        $bundles = SaasBundle::query()
            ->where('is_active', true)
            ->orderBy('monthly_price')
            ->get()
            ->map(function (SaasBundle $bundle) use ($moduleNamesById): array {
                $moduleIds = is_array($bundle->module_ids) ? $bundle->module_ids : [];
                $moduleNames = array_values(array_filter(array_map(
                    static fn (mixed $id): ?string => $moduleNamesById->get((int) $id),
                    $moduleIds,
                )));

                return [
                    'id' => (int) $bundle->getKey(),
                    'slug' => $bundle->slug,
                    'name' => $bundle->name,
                    'formatted_monthly_price' => $this->formatRupiah((string) $bundle->monthly_price),
                    'formatted_annual_price' => $this->formatRupiah((string) $bundle->annual_price),
                    'module_names_text' => $moduleNames !== [] ? implode(', ', $moduleNames) : 'Paket Kustom',
                    'module_count' => count($moduleNames),
                ];
            })
            ->values()
            ->all();

        $subscriptions = SaasSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->with('bundle')
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(function (SaasSubscription $subscription) use ($moduleNamesById): array {
                $itemLabel = $subscription->bundle instanceof SaasBundle
                    ? $subscription->bundle->name
                    : implode(', ', array_values(array_filter(array_map(
                        static fn (mixed $id): string => (string) ($moduleNamesById->get((int) $id) ?? "Modul #{$id}"),
                        is_array($subscription->module_ids) ? $subscription->module_ids : [],
                    ))));

                $months = max(1, (int) $subscription->duration_months);
                $paymentMode = $subscription->payment_mode instanceof MidtransPaymentMode
                    ? $subscription->payment_mode
                    : MidtransPaymentMode::Snap;
                $channelSlug = (string) ($subscription->payment_channel ?? ($paymentMode === MidtransPaymentMode::Snap ? 'snap' : 'qris'));
                $channelEnum = MidtransCoreChannel::tryFrom($channelSlug);
                $channelLabel = $paymentMode === MidtransPaymentMode::Snap
                    ? 'Midtrans Snap'
                    : ($channelEnum?->label() ?? strtoupper($channelSlug));

                $hasInstructions = $subscription->status === SubscriptionStatus::Pending && (
                    filled($subscription->payment_url)
                    || filled($subscription->midtrans_snap_token)
                    || filled($subscription->qris_url)
                    || filled($subscription->qris_string)
                    || filled($subscription->va_number)
                );

                return [
                    'id' => (int) $subscription->getKey(),
                    'order_number' => $subscription->order_number,
                    'item_label' => $itemLabel !== '' ? $itemLabel : 'Langganan SaaS',
                    'duration_label' => "{$months} bln",
                    'formatted_amount' => $this->formatRupiah((string) $subscription->amount),
                    'status_label' => $this->resolveSubscriptionStatusLabel($subscription->status),
                    'status_color' => $this->resolveSubscriptionStatusColor($subscription->status),
                    'is_pending' => $subscription->status === SubscriptionStatus::Pending,
                    'payment_mode' => $paymentMode->value,
                    'payment_channel_label' => $channelLabel,
                    'has_instructions' => $hasInstructions,
                    'payment_url' => $subscription->payment_url,
                    'created_at_label' => $subscription->created_at?->format('d M Y H:i') ?? '-',
                ];
            })
            ->values()
            ->all();

        return [
            'owned' => $owned,
            'available_addons' => $availableAddons,
            'bundles' => $bundles,
            'subscriptions' => $subscriptions,
        ];
    }

    /**
     * Build the Kledo-style Indonesian billing overview (hero summary, plans, add-on cards, and invoice history).
     *
     * @return array{
     *     hero: array{
     *         plan_title: string,
     *         status_label: string,
     *         status_color: string,
     *         expiry_summary: string,
     *         active_module_pills: list<string>,
     *         recommended_upgrade_bundle_id: int|null,
     *         pending_count: int,
     *         latest_pending_id: int|null,
     *         latest_pending_order_number: string|null
     *     },
     *     max_yearly_savings_percent: int,
     *     plans: list<array{
     *         id: int,
     *         slug: string,
     *         name: string,
     *         description: string,
     *         is_popular: bool,
     *         is_current: bool,
     *         is_free_monthly: bool,
     *         is_free_yearly: bool,
     *         monthly_price_formatted: string,
     *         yearly_price_formatted: string,
     *         yearly_monthly_equivalent_formatted: string,
     *         yearly_discount_formatted: string,
     *         yearly_savings_percent: int,
     *         has_yearly_discount: bool,
     *         features: list<string>,
     *         cta_label: string,
     *         cta_disabled: bool,
     *         cta_color: string
     *     }>,
     *     addon_modules: list<array{
     *         module_id: int,
     *         name: string,
     *         description: string,
     *         is_owned: bool,
     *         is_active: bool,
     *         is_trial: bool,
     *         is_expired: bool,
     *         status_label: string,
     *         status_color: string,
     *         expires_at_label: string,
     *         monthly_price_formatted: string,
     *         yearly_price_formatted: string,
     *         prerequisite_text: string|null,
     *         cta_label: string,
     *         cta_color: string
     *     }>,
     *     invoices: list<array{
     *         id: int,
     *         order_number: string,
     *         item_label: string,
     *         cycle_label: string,
     *         payment_method_label: string,
     *         formatted_amount: string,
     *         created_at_label: string,
     *         paid_at_label: string|null,
     *         status_value: string,
     *         status_label: string,
     *         status_color: string,
     *         is_pending: bool,
     *         is_paid: bool,
     *         can_resume: bool
     *     }>
     * }
     */
    public function getBillingOverviewForCompany(Company $company): array
    {
        $timezone = $this->paymentGatewayResolver->resolveTenantTimezone($company);

        $ownedRecords = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->with('module')
            ->get();

        $ownedByModuleId = $ownedRecords->keyBy('module_id');

        $allModules = SaasModule::query()
            ->orderBy('id')
            ->get();

        $moduleNamesBySlug = $allModules->pluck('name', 'slug');
        $moduleNamesById = $allModules->pluck('name', 'id');

        $activeOwnedRecords = $ownedRecords->filter(
            static fn (CompanyModule $entitlement): bool => $entitlement->module instanceof SaasModule && $entitlement->isCurrentlyActive(),
        );

        $activePaidSlugs = $activeOwnedRecords
            ->filter(static fn (CompanyModule $entitlement): bool => ! $entitlement->is_trial)
            ->map(static fn (CompanyModule $entitlement): string => (string) $entitlement->module->slug)
            ->values()
            ->all();

        $activeAllModuleNames = $activeOwnedRecords
            ->map(static fn (CompanyModule $entitlement): string => (string) $entitlement->module->name)
            ->unique()
            ->values()
            ->all();

        $isOnActiveTrial = $company->isOnActiveTrial();
        $hasActivePaid = $company->hasActivePaidModule();
        $hasExpiredTrial = $company->hasExpiredTrial();

        $currentPlanSlug = $this->resolveCurrentPlanSlug($activePaidSlugs, $hasActivePaid, $isOnActiveTrial);
        $planTitle = $this->resolveHeroPlanTitle($currentPlanSlug, $hasActivePaid, $isOnActiveTrial);
        [$heroStatusLabel, $heroStatusColor] = $this->resolveHeroStatusBadge($company, $hasActivePaid, $isOnActiveTrial, $hasExpiredTrial);
        $expirySummary = $this->resolveHeroExpirySummary($company, $activeOwnedRecords, $hasActivePaid, $isOnActiveTrial, $hasExpiredTrial, $timezone);

        $catalogBundles = $this->catalogPricingService->getActiveBundles('id', forLandingOnly: false);
        $catalogModules = $this->catalogPricingService->getActiveModules('id', forLandingOnly: false);

        $maxSavingsPercent = 0;
        $plans = [];

        foreach ($catalogBundles as $bundle) {
            $savingsPercent = (int) ($bundle['yearly_savings_percent'] ?? 0);

            if ($savingsPercent > $maxSavingsPercent) {
                $maxSavingsPercent = $savingsPercent;
            }

            $slug = (string) $bundle['slug'];
            $name = (string) $bundle['name'];
            $isFreeMonthly = (bool) $bundle['is_free_monthly'];
            $isFreeYearly = (bool) $bundle['is_free_yearly'];
            $isCurrent = $currentPlanSlug === $slug && ! $isOnActiveTrial;
            $isPopular = (bool) ($bundle['is_popular'] ?? false);

            [$ctaLabel, $ctaDisabled, $ctaColor] = $this->resolvePlanCta($slug, $name, $currentPlanSlug, $isOnActiveTrial, $isFreeMonthly);

            $plans[] = [
                'id' => (int) $bundle['id'],
                'slug' => $slug,
                'name' => $name,
                'description' => (string) ($bundle['description'] ?? ''),
                'is_popular' => $isPopular,
                'badge_label' => $bundle['badge_label'] ?? null,
                'promo_badge' => $bundle['promo_badge'] ?? null,
                'is_current' => $isCurrent,
                'is_free_monthly' => $isFreeMonthly,
                'is_free_yearly' => $isFreeYearly,
                'has_active_monthly_promo' => (bool) ($bundle['has_active_monthly_promo'] ?? false),
                'has_active_yearly_promo' => (bool) ($bundle['has_active_yearly_promo'] ?? false),
                'monthly_normal_formatted' => (string) $bundle['monthly_normal_formatted'],
                'monthly_price_formatted' => (string) $bundle['monthly_effective_formatted'],
                'yearly_normal_formatted' => (string) $bundle['yearly_normal_formatted'],
                'yearly_price_formatted' => (string) $bundle['yearly_effective_formatted'],
                'yearly_monthly_equivalent_formatted' => (string) $bundle['yearly_monthly_equivalent_formatted'],
                'yearly_discount_formatted' => (string) $bundle['yearly_savings_formatted'],
                'yearly_savings_percent' => $savingsPercent,
                'has_yearly_discount' => (bool) ($bundle['has_yearly_discount'] ?? false),
                'features' => $bundle['feature_labels'],
                'feature_items' => $bundle['features'],
                'cta_label' => $ctaLabel,
                'cta_disabled' => $ctaDisabled,
                'cta_color' => $ctaColor,
            ];
        }

        $addonModules = array_map(function (array $module) use ($ownedByModuleId, $timezone): array {
            $moduleId = (int) $module['id'];
            /** @var CompanyModule|null $entitlement */
            $entitlement = $ownedByModuleId->get($moduleId);
            $isOwned = $entitlement instanceof CompanyModule;
            $isExpired = $entitlement instanceof CompanyModule
                && ($entitlement->status === CompanyModuleStatus::Expired || ($entitlement->expires_at !== null && $entitlement->expires_at->isPast()));
            $isCurrentlyActive = $entitlement instanceof CompanyModule && $entitlement->isCurrentlyActive();
            $isTrial = $isCurrentlyActive && $entitlement->is_trial;

            $expiresFormatted = $entitlement?->expires_at !== null
                ? $entitlement->expires_at->copy()->timezone($timezone)->locale('id')->translatedFormat('d M Y')
                : 'Tanpa Batas';

            if ($isTrial) {
                $statusLabel = "Trial hingga {$expiresFormatted}";
                $statusColor = 'info';
            } elseif ($isCurrentlyActive) {
                $statusLabel = 'Aktif';
                $statusColor = 'success';
            } elseif ($isExpired) {
                $statusLabel = 'Kedaluwarsa';
                $statusColor = 'danger';
            } else {
                $statusLabel = 'Tersedia';
                $statusColor = 'gray';
            }

            $requiredNames = is_array($module['required_module_names'] ?? null) ? $module['required_module_names'] : [];

            return [
                'module_id' => $moduleId,
                'name' => (string) $module['name'],
                'description' => (string) ($module['description'] ?? ''),
                'is_owned' => $isOwned,
                'is_active' => $isCurrentlyActive,
                'is_trial' => $isTrial,
                'is_expired' => $isExpired,
                'status_label' => $statusLabel,
                'status_color' => $statusColor,
                'expires_at_label' => $isOwned ? $expiresFormatted : '-',
                'has_active_monthly_promo' => (bool) ($module['has_active_monthly_promo'] ?? false),
                'has_active_yearly_promo' => (bool) ($module['has_active_yearly_promo'] ?? false),
                'monthly_normal_formatted' => (string) $module['monthly_normal_formatted'],
                'monthly_price_formatted' => (string) $module['monthly_effective_formatted'],
                'yearly_normal_formatted' => (string) $module['yearly_normal_formatted'],
                'yearly_price_formatted' => (string) $module['yearly_effective_formatted'],
                'prerequisite_text' => $requiredNames !== [] ? 'Membutuhkan: '.implode(', ', $requiredNames) : null,
                'cta_label' => $isCurrentlyActive ? 'Perpanjang Modul' : 'Aktifkan Modul',
                'cta_color' => $isCurrentlyActive ? 'gray' : 'primary',
            ];
        }, $catalogModules);

        $subscriptionRows = SaasSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->with('bundle')
            ->latest('id')
            ->limit(25)
            ->get();

        $pendingSubscriptions = $subscriptionRows->filter(
            static fn (SaasSubscription $subscription): bool => $subscription->status === SubscriptionStatus::Pending,
        );

        /** @var SaasSubscription|null $latestPending */
        $latestPending = $pendingSubscriptions->first();

        $invoices = $subscriptionRows->map(function (SaasSubscription $subscription) use ($moduleNamesById, $timezone): array {
            $itemLabel = $subscription->bundle instanceof SaasBundle
                ? "Paket {$subscription->bundle->name}"
                : implode(', ', array_values(array_filter(array_map(
                    static fn (mixed $id): string => (string) ($moduleNamesById->get((int) $id) ?? "Modul #{$id}"),
                    is_array($subscription->module_ids) ? $subscription->module_ids : [],
                ))));

            $months = max(1, (int) $subscription->duration_months);
            $cycleLabel = match (true) {
                $subscription->billing_cycle === 'yearly' || $months === 12 => 'Tahunan',
                $subscription->billing_cycle === 'monthly' || $months === 1 => 'Bulanan',
                default => "{$months} Bulan",
            };

            $paymentMethodLabel = $this->resolvePaymentChannelLabel($subscription);
            $canResume = $subscription->status === SubscriptionStatus::Pending && (
                filled($subscription->midtrans_snap_token)
                || filled($subscription->payment_url)
                || filled($subscription->qris_url)
                || filled($subscription->qris_string)
                || filled($subscription->va_number)
            );

            return [
                'id' => (int) $subscription->getKey(),
                'order_number' => $subscription->order_number,
                'item_label' => $itemLabel !== '' ? $itemLabel : 'Langganan SaaS',
                'cycle_label' => $cycleLabel,
                'payment_method_label' => $paymentMethodLabel,
                'formatted_amount' => $this->formatRupiah((string) $subscription->amount),
                'created_at_label' => $subscription->created_at !== null
                    ? $subscription->created_at->copy()->timezone($timezone)->locale('id')->translatedFormat('d M Y, H:i')
                    : '-',
                'paid_at_label' => $subscription->paid_at !== null
                    ? $subscription->paid_at->copy()->timezone($timezone)->locale('id')->translatedFormat('d M Y')
                    : null,
                'status_value' => $subscription->status->value,
                'status_label' => $this->resolveIndonesianSubscriptionStatusLabel($subscription->status),
                'status_color' => $this->resolveSubscriptionStatusColor($subscription->status),
                'is_pending' => $subscription->status === SubscriptionStatus::Pending,
                'is_paid' => $subscription->status === SubscriptionStatus::Paid,
                'can_resume' => $canResume,
            ];
        })->values()->all();

        $recommendedBundleId = $this->resolveRecommendedUpgradeBundleIdFromCatalog($catalogBundles, $currentPlanSlug);

        return [
            'hero' => [
                'plan_title' => $planTitle,
                'status_label' => $heroStatusLabel,
                'status_color' => $heroStatusColor,
                'expiry_summary' => $expirySummary,
                'active_module_pills' => $activeAllModuleNames !== []
                    ? $activeAllModuleNames
                    : ['Penjualan, Pembelian & Manajemen Staf'],
                'recommended_upgrade_bundle_id' => $recommendedBundleId,
                'pending_count' => $pendingSubscriptions->count(),
                'latest_pending_id' => $latestPending instanceof SaasSubscription ? (int) $latestPending->getKey() : null,
                'latest_pending_order_number' => $latestPending?->order_number,
            ],
            'max_yearly_savings_percent' => $maxSavingsPercent,
            'plans' => $plans,
            'addon_modules' => $addonModules,
            'invoices' => $invoices,
        ];
    }

    /**
     * Map module entitlement status to a concise UI label.
     */
    private function resolveStatusLabel(CompanyModuleStatus $status): string
    {
        return match ($status) {
            CompanyModuleStatus::Active => 'Active',
            CompanyModuleStatus::Trial => 'Trial',
            CompanyModuleStatus::Expired => 'Expired',
            CompanyModuleStatus::Inactive => 'Inactive',
        };
    }

    /**
     * Map module entitlement status to a Filament semantic badge color.
     */
    private function resolveStatusColor(CompanyModuleStatus $status): string
    {
        return match ($status) {
            CompanyModuleStatus::Active => 'success',
            CompanyModuleStatus::Trial => 'info',
            CompanyModuleStatus::Expired => 'danger',
            CompanyModuleStatus::Inactive => 'gray',
        };
    }

    /**
     * Map SaaS subscription status to a concise display label.
     */
    private function resolveSubscriptionStatusLabel(SubscriptionStatus $status): string
    {
        return match ($status) {
            SubscriptionStatus::Pending => 'Pending',
            SubscriptionStatus::Paid => 'Paid',
            SubscriptionStatus::Failed => 'Failed',
            SubscriptionStatus::Expired => 'Expired',
            SubscriptionStatus::Cancelled => 'Cancelled',
        };
    }

    /**
     * Map SaaS subscription status to an Indonesian Kledo-style billing badge label.
     */
    private function resolveIndonesianSubscriptionStatusLabel(SubscriptionStatus $status): string
    {
        return match ($status) {
            SubscriptionStatus::Pending => 'Menunggu Bayar',
            SubscriptionStatus::Paid => 'Lunas',
            SubscriptionStatus::Failed => 'Gagal',
            SubscriptionStatus::Expired => 'Kedaluwarsa',
            SubscriptionStatus::Cancelled => 'Dibatalkan',
        };
    }

    /**
     * Map SaaS subscription status to a Filament semantic badge color.
     */
    private function resolveSubscriptionStatusColor(SubscriptionStatus $status): string
    {
        return match ($status) {
            SubscriptionStatus::Pending => 'warning',
            SubscriptionStatus::Paid => 'success',
            SubscriptionStatus::Cancelled => 'gray',
            SubscriptionStatus::Failed, SubscriptionStatus::Expired => 'danger',
        };
    }

    /**
     * Format a decimal string as an Indonesian Rupiah currency label strictly without float precision drift.
     */
    private function formatRupiah(string $amount): string
    {
        $normalized = bcadd($amount, '0', self::MONEY_SCALE);
        $isNegative = str_starts_with($normalized, '-');
        $unsigned = $isNegative ? substr($normalized, 1) : $normalized;
        [$integerPart] = explode('.', $unsigned);
        $cleanInt = ltrim($integerPart, '0');

        if ($cleanInt === '') {
            $cleanInt = '0';
        }

        $grouped = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $cleanInt) ?? $cleanInt;

        return ($isNegative ? '-Rp ' : 'Rp ').$grouped;
    }

    /**
     * Compute rounded integer savings percentage using bcmath without floating-point drift.
     */
    private function calculateSavingsPercent(string $normalPrice, string $discountAmount): int
    {
        if (bccomp($normalPrice, '0.0000', self::MONEY_SCALE) <= 0 || bccomp($discountAmount, '0.0000', self::MONEY_SCALE) <= 0) {
            return 0;
        }

        $percentage = bcdiv(bcmul($discountAmount, '100', self::MONEY_SCALE), $normalPrice, self::MONEY_SCALE);

        return (int) bcadd($percentage, '0.5', 0);
    }

    /**
     * Determine the company's current plan tier slug from active paid modules.
     *
     * @param  list<string>  $activePaidSlugs
     */
    private function resolveCurrentPlanSlug(array $activePaidSlugs, bool $hasActivePaid, bool $isOnActiveTrial): string
    {
        if (! $hasActivePaid) {
            return $isOnActiveTrial ? 'trial' : 'starter';
        }

        $hasAccounting = in_array('accounting', $activePaidSlugs, true);
        $hasInventory = in_array('inventory', $activePaidSlugs, true);
        $hasPos = in_array('pos', $activePaidSlugs, true);

        if ($hasAccounting && $hasInventory && $hasPos) {
            return 'elite';
        }

        if ($hasAccounting && $hasInventory) {
            return 'pro';
        }

        return 'custom';
    }

    /**
     * Resolve the Indonesian hero card title reflecting the company's active plan or trial state.
     */
    private function resolveHeroPlanTitle(string $currentPlanSlug, bool $hasActivePaid, bool $isOnActiveTrial): string
    {
        if (! $hasActivePaid && $isOnActiveTrial) {
            return 'Free Trial — Paket Elite';
        }

        return match ($currentPlanSlug) {
            'elite' => 'Paket Elite',
            'pro' => 'Paket Pro',
            'custom' => 'Paket Add-On Aktif',
            default => 'Paket Starter',
        };
    }

    /**
     * Resolve hero status badge label and semantic Filament color.
     *
     * @return array{0: string, 1: string}
     */
    private function resolveHeroStatusBadge(
        Company $company,
        bool $hasActivePaid,
        bool $isOnActiveTrial,
        bool $hasExpiredTrial,
    ): array {
        if ($hasActivePaid) {
            return ['Aktif', 'success'];
        }

        if ($isOnActiveTrial) {
            return ['Trial Aktif', $company->trialDaysRemaining() <= 3 ? 'warning' : 'info'];
        }

        if ($hasExpiredTrial) {
            return ['Trial Berakhir', 'danger'];
        }

        return ['Aktif', 'gray'];
    }

    /**
     * Resolve the hero expiration date / trial countdown summary text in Indonesian.
     *
     * @param  \Illuminate\Support\Collection<int, CompanyModule>  $activeOwnedRecords
     */
    private function resolveHeroExpirySummary(
        Company $company,
        \Illuminate\Support\Collection $activeOwnedRecords,
        bool $hasActivePaid,
        bool $isOnActiveTrial,
        bool $hasExpiredTrial,
        string $timezone,
    ): string {
        if ($isOnActiveTrial && ! $hasActivePaid) {
            $daysLeft = $company->trialDaysRemaining();
            /** @var Carbon|null $trialUntil */
            $trialUntil = $activeOwnedRecords
                ->filter(static fn (CompanyModule $entitlement): bool => $entitlement->is_trial && $entitlement->expires_at !== null)
                ->pluck('expires_at')
                ->sortDesc()
                ->first() ?? $company->trial_ends_at;

            $untilLabel = $trialUntil instanceof Carbon
                ? $trialUntil->copy()->timezone($timezone)->locale('id')->translatedFormat('d M Y')
                : '-';

            return "Sisa {$daysLeft} hari masa uji coba • Berakhir {$untilLabel}";
        }

        if ($hasActivePaid) {
            /** @var Carbon|null $latestPaidExpiry */
            $latestPaidExpiry = $activeOwnedRecords
                ->filter(static fn (CompanyModule $entitlement): bool => ! $entitlement->is_trial && $entitlement->expires_at !== null)
                ->pluck('expires_at')
                ->sortDesc()
                ->first();

            if ($latestPaidExpiry instanceof Carbon) {
                $untilLabel = $latestPaidExpiry->copy()->timezone($timezone)->locale('id')->translatedFormat('d M Y');

                return "Aktif hingga {$untilLabel}";
            }

            return 'Langganan aktif tanpa batas waktu';
        }

        if ($hasExpiredTrial) {
            return 'Masa uji coba telah berakhir — Upgrade ke Pro atau Elite untuk mengaktifkan kembali modul lengkap.';
        }

        return 'Paket dasar aktif — Upgrade kapan saja untuk membuka Akuntansi, Inventori, dan Kasir POS.';
    }

    /**
     * Build concrete Indonesian feature bullet points for a bundle card.
     *
     * @param  list<string>  $bundleModuleNames
     * @return list<string>
     */
    private function buildPlanFeatureChecklist(string $bundleSlug, array $bundleModuleNames): array
    {
        if ($bundleSlug === 'starter' || $bundleModuleNames === []) {
            return self::STARTER_CORE_FEATURES;
        }

        return array_values(array_unique([
            'Semua fitur inti Starter (Penjualan, Pembelian, Kontak & Staf)',
            ...$bundleModuleNames,
        ]));
    }

    /**
     * Resolve context-aware CTA label, disabled flag, and button color for a plan card.
     *
     * @return array{0: string, 1: bool, 2: string}
     */
    private function resolvePlanCta(
        string $bundleSlug,
        string $bundleName,
        string $currentPlanSlug,
        bool $isOnActiveTrial,
        bool $isFree,
    ): array {
        if ($bundleSlug === $currentPlanSlug && ! $isOnActiveTrial) {
            if ($bundleSlug === 'starter' && $isFree) {
                return ['Paket Dasar Aktif', true, 'gray'];
            }

            return ['Perpanjang Paket', false, 'primary'];
        }

        if (in_array($bundleSlug, ['pro', 'elite'], true)) {
            return ["Upgrade ke {$bundleName}", false, 'primary'];
        }

        return ['Pilih Paket', false, 'gray'];
    }

    /**
     * Resolve the default target bundle ID for the hero Upgrade / Perpanjang quick CTA button from catalog arrays.
     *
     * @param  list<array<string, mixed>>  $catalogBundles
     */
    private function resolveRecommendedUpgradeBundleIdFromCatalog(array $catalogBundles, string $currentPlanSlug): ?int
    {
        if ($catalogBundles === []) {
            return null;
        }

        $preferredSlug = match ($currentPlanSlug) {
            'pro', 'elite' => 'elite',
            default => 'pro',
        };

        foreach ($catalogBundles as $bundle) {
            if (($bundle['slug'] ?? '') === $preferredSlug) {
                return (int) $bundle['id'];
            }
        }

        foreach ($catalogBundles as $bundle) {
            if (($bundle['slug'] ?? '') === 'pro') {
                return (int) $bundle['id'];
            }
        }

        $last = $catalogBundles[array_key_last($catalogBundles)];

        return isset($last['id']) ? (int) $last['id'] : null;
    }

    /**
     * Resolve a friendly Indonesian payment method label for a subscription invoice record.
     */
    private function resolvePaymentChannelLabel(SaasSubscription $subscription): string
    {
        $channelSlug = strtolower(trim((string) ($subscription->payment_channel ?? '')));
        $channelEnum = MidtransCoreChannel::tryFrom($channelSlug);

        if ($channelEnum instanceof MidtransCoreChannel) {
            return $channelEnum->label();
        }

        if ($channelSlug === 'echannel') {
            return MidtransCoreChannel::MandiriVa->label();
        }

        if ($channelSlug === 'other_qris') {
            return MidtransCoreChannel::Qris->label();
        }

        return 'Midtrans Snap';
    }
}
