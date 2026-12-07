<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use App\Models\Company;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Platform\Data\MidtransCredentials;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Enums\GatewayOwner;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransDisplayMode;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasPaymentLog;
use Modules\Platform\Models\SaasSubscription;
use RuntimeException;
use Throwable;

/**
 * Handles SaaS bundle and add-on module subscription checkouts via Platform Midtrans Snap and Core API.
 */
class SaasSubscriptionCheckoutService
{
    private const MONEY_SCALE = 4;

    private const MAX_DURATION_MONTHS = 60;

    private const SNAP_EXPIRY_MINUTES = 15;

    /**
     * Core Starter capabilities included across every plan when a bundle has no paid add-on module rows.
     *
     * @var list<string>
     */
    private const STARTER_CORE_FEATURES = [
        'Penjualan, Penawaran & Link Pembayaran /pay',
        'Pembelian & Manajemen Tagihan Utang',
        'Master Kontak & Katalog Produk',
        'Manajemen Staf & Hak Akses (RBAC)',
    ];

    /**
     * Inject Platform gateway resolver, webhook sync, config, centralized catalog pricing, and promo code services.
     */
    public function __construct(
        private readonly PaymentGatewayResolver $paymentGatewayResolver,
        private readonly SaasMidtransWebhookService $webhookService,
        private readonly PlatformPaymentConfigService $configService,
        private readonly SaasCatalogPricingService $catalogPricingService,
        private readonly SaasPromoCodeService $promoCodeService,
    ) {}

    /**
     * Preview checkout pricing, yearly savings, included modules, and estimated validity period without mutating the database.
     *
     * @return array{
     *     item_type: string,
     *     item_id: int,
     *     item_name: string,
     *     item_description: string,
     *     included_module_names: list<string>,
     *     billing_cycle: string,
     *     billing_cycle_label: string,
     *     duration_months: int,
     *     subtotal_raw: string,
     *     discount_raw: string,
     *     total_raw: string,
     *     subtotal_formatted: string,
     *     discount_formatted: string,
     *     has_discount: bool,
     *     total_formatted: string,
     *     savings_percent: int,
     *     savings_badge: string|null,
     *     effective_from_formatted: string,
     *     effective_until_formatted: string,
     *     effective_period_text: string
     * }
     */
    public function previewCheckout(
        Company $company,
        string $itemType,
        int $itemId,
        string $billingCycle = 'monthly',
        ?string $promoCode = null,
    ): array {
        $normalizedType = strtolower(trim($itemType));
        $normalizedCycle = strtolower(trim($billingCycle));

        if (! in_array($normalizedType, ['bundle', 'module'], true)) {
            throw new InvalidArgumentException("Unsupported checkout item type [{$itemType}].");
        }

        if (! in_array($normalizedCycle, ['monthly', 'yearly'], true)) {
            throw new InvalidArgumentException("Unsupported billing cycle [{$billingCycle}].");
        }

        $durationMonths = $normalizedCycle === 'yearly' ? 12 : 1;
        $cycleLabel = $normalizedCycle === 'yearly' ? 'Tahunan (12 Bulan)' : 'Bulanan (1 Bulan)';

        if ($normalizedType === 'bundle') {
            $bundle = SaasBundle::query()->find($itemId);

            if (! $bundle instanceof SaasBundle) {
                throw new DomainException('Paket langganan tidak ditemukan.');
            }

            if (! $bundle->is_active) {
                throw new DomainException("Paket [{$bundle->name}] sedang tidak aktif.");
            }

            $preview = $this->buildBundlePreview($company, $bundle, $normalizedCycle, $cycleLabel, $durationMonths);
        } else {
            $module = SaasModule::query()->find($itemId);

            if (! $module instanceof SaasModule) {
                throw new DomainException('Modul add-on tidak ditemukan.');
            }

            $preview = $this->buildModulePreview($company, $module, $normalizedCycle, $cycleLabel, $durationMonths);
        }

        return $this->applyPromoCodeToPreview($company, $preview, $promoCode);
    }

    /**
     * Return grouped Direct-to-Channel Midtrans Platform payment options filtered by PlatformPaymentConfigService enabled_channels.
     *
     * @return list<array{
     *     group_key: string,
     *     group_label: string,
     *     group_description: string,
     *     channels: list<array{
     *         value: string,
     *         label: string,
     *         description: string,
     *         snap_code: string
     *     }>
     * }>
     */
    public function getDirectPaymentChannelGroups(bool $onlyEnabled = true): array
    {
        $allGroups = [
            [
                'group_key' => 'qris',
                'group_label' => 'QRIS',
                'group_description' => 'Scan dengan GoPay, OVO, DANA, ShopeePay, atau Mobile Banking',
                'channels' => [
                    [
                        'value' => MidtransCoreChannel::Qris->value,
                        'label' => 'QRIS',
                        'description' => 'Scan dengan GoPay, OVO, DANA, ShopeePay, atau Mobile Banking',
                        'snap_code' => MidtransCoreChannel::Qris->toSnapCode(),
                    ],
                ],
            ],
            [
                'group_key' => 'va',
                'group_label' => 'Virtual Account Bank',
                'group_description' => 'Transfer otomatis terverifikasi melalui Virtual Account bank pilihan Anda',
                'channels' => [
                    [
                        'value' => MidtransCoreChannel::BcaVa->value,
                        'label' => 'BCA Virtual Account',
                        'description' => 'Bayar lewat myBCA, BCA mobile, atau ATM BCA',
                        'snap_code' => MidtransCoreChannel::BcaVa->toSnapCode(),
                    ],
                    [
                        'value' => MidtransCoreChannel::BniVa->value,
                        'label' => 'BNI Virtual Account',
                        'description' => 'Bayar lewat wondr by BNI, BNI Mobile, atau ATM BNI',
                        'snap_code' => MidtransCoreChannel::BniVa->toSnapCode(),
                    ],
                    [
                        'value' => MidtransCoreChannel::BriVa->value,
                        'label' => 'BRI Virtual Account',
                        'description' => 'Bayar lewat BRImo atau ATM BRI',
                        'snap_code' => MidtransCoreChannel::BriVa->toSnapCode(),
                    ],
                    [
                        'value' => MidtransCoreChannel::MandiriVa->value,
                        'label' => 'Mandiri Bill / Virtual Account',
                        'description' => 'Bayar lewat Livin\' by Mandiri atau ATM Mandiri',
                        'snap_code' => MidtransCoreChannel::MandiriVa->toSnapCode(),
                    ],
                    [
                        'value' => MidtransCoreChannel::PermataVa->value,
                        'label' => 'Permata Virtual Account',
                        'description' => 'Bayar lewat PermataMobile X atau jaringan ATM Bersama',
                        'snap_code' => MidtransCoreChannel::PermataVa->toSnapCode(),
                    ],
                ],
            ],
            [
                'group_key' => 'ewallet',
                'group_label' => 'E-Wallet',
                'group_description' => 'Konfirmasi cepat langsung dari aplikasi dompet digital Anda',
                'channels' => [
                    [
                        'value' => MidtransCoreChannel::Gopay->value,
                        'label' => 'GoPay',
                        'description' => 'Bayar instan melalui aplikasi Gojek / GoPay',
                        'snap_code' => MidtransCoreChannel::Gopay->toSnapCode(),
                    ],
                    [
                        'value' => MidtransCoreChannel::ShopeePay->value,
                        'label' => 'ShopeePay',
                        'description' => 'Bayar instan melalui aplikasi Shopee / ShopeePay',
                        'snap_code' => MidtransCoreChannel::ShopeePay->toSnapCode(),
                    ],
                ],
            ],
        ];

        if (! $onlyEnabled) {
            return $allGroups;
        }

        $filteredGroups = [];

        foreach ($allGroups as $group) {
            $enabledInGroup = array_values(array_filter(
                $group['channels'],
                fn (array $channel): bool => $this->configService->isChannelEnabled($channel['value']),
            ));

            if ($enabledInGroup === []) {
                continue;
            }

            $group['channels'] = $enabledInGroup;
            $filteredGroups[] = $group;
        }

        return $filteredGroups;
    }

    /**
     * Create a Direct-to-Channel Platform Midtrans Snap subscription invoice for a bundle or add-on module.
     */
    public function createDirectSnapCheckout(
        Company $company,
        string $itemType,
        int $itemId,
        string $billingCycle,
        string $paymentChannel,
        ?string $promoCode = null,
        ?int $userId = null,
    ): SaasSubscription {
        $diagnostics = $this->configService->getReadinessDiagnostics();

        if (! $diagnostics['is_ready']) {
            throw new DomainException($diagnostics['issues'][0] ?? 'Gateway pembayaran Midtrans Platform belum siap digunakan.');
        }

        $normalizedType = strtolower(trim($itemType));
        $normalizedCycle = strtolower(trim($billingCycle));

        if (! in_array($normalizedCycle, ['monthly', 'yearly'], true)) {
            throw new InvalidArgumentException("Unsupported billing cycle [{$billingCycle}].");
        }

        $durationMonths = $normalizedCycle === 'yearly' ? 12 : 1;
        $resolvedChannel = $this->resolveDirectPaymentChannel($paymentChannel);

        if (! $this->configService->isChannelEnabled($resolvedChannel->value)) {
            throw new DomainException("Metode pembayaran [{$resolvedChannel->label()}] sedang tidak diaktifkan oleh pengelola platform.");
        }

        if ($normalizedType === 'bundle') {
            $bundle = SaasBundle::query()->find($itemId);

            if (! $bundle instanceof SaasBundle) {
                throw new DomainException('Paket langganan tidak ditemukan.');
            }

            return $this->checkoutBundle(
                company: $company,
                bundle: $bundle,
                durationMonths: $durationMonths,
                paymentMode: MidtransPaymentMode::Snap,
                coreChannel: $resolvedChannel,
                promoCode: $promoCode,
                userId: $userId,
            );
        }

        if ($normalizedType === 'module') {
            $module = SaasModule::query()->find($itemId);

            if (! $module instanceof SaasModule) {
                throw new DomainException('Modul add-on tidak ditemukan.');
            }

            return $this->checkoutModule(
                company: $company,
                module: $module,
                durationMonths: $durationMonths,
                paymentMode: MidtransPaymentMode::Snap,
                coreChannel: $resolvedChannel,
                promoCode: $promoCode,
                userId: $userId,
            );
        }

        throw new InvalidArgumentException("Unsupported checkout item type [{$itemType}].");
    }

    /**
     * Actively synchronize a pending subscription invoice against Midtrans Platform Status API and activate modules on settlement.
     */
    public function syncSubscriptionPaymentStatus(SaasSubscription $subscription): SaasSubscription
    {
        return $this->webhookService->syncSubscriptionStatusFromMidtrans($subscription);
    }

    /**
     * Cancel a pending subscription invoice via Midtrans Platform Cancel API safely and mark it cancelled locally.
     */
    public function cancelPendingSubscriptionPayment(SaasSubscription $subscription, ?string $reason = null): SaasSubscription
    {
        return DB::transaction(function () use ($subscription, $reason): SaasSubscription {
            /** @var SaasSubscription|null $locked */
            $locked = SaasSubscription::query()
                ->withoutGlobalScope('company')
                ->whereKey($subscription->getKey())
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof SaasSubscription) {
                throw new DomainException('Tagihan langganan tidak ditemukan.');
            }

            if ($locked->status !== SubscriptionStatus::Pending) {
                throw new DomainException('Hanya tagihan langganan berstatus menunggu pembayaran yang dapat dibatalkan.');
            }

            $httpStatus = null;
            $cancelResponse = null;

            /** Call Midtrans Platform Cancel API using Platform server key (best-effort so local cancellation always succeeds). */
            try {
                $credentials = $this->paymentGatewayResolver->resolveForPlatformSubscription();
                $coreBaseUrl = $this->paymentGatewayResolver->resolveCoreBaseUrl($credentials->isProduction);

                $response = Http::withBasicAuth($credentials->serverKey, '')
                    ->acceptJson()
                    ->asJson()
                    ->timeout(10)
                    ->post("{$coreBaseUrl}/{$locked->order_number}/cancel");

                $httpStatus = $response->status();
                $decoded = $response->json();
                $cancelResponse = is_array($decoded) ? $decoded : ['raw_body' => $response->body()];
            } catch (Throwable $exception) {
                $cancelResponse = ['error' => $exception->getMessage()];
            }

            $locked->update([
                'status' => SubscriptionStatus::Cancelled,
                'cancelled_at' => now(),
            ]);

            /** Release any reserved promo code redemption so the quota immediately returns. */
            $this->promoCodeService->releaseRedemption($locked);

            SaasPaymentLog::query()->create([
                'saas_subscription_id' => $locked->getKey(),
                'trx_order_id' => null,
                'gateway_owner' => GatewayOwner::Platform,
                'event' => 'midtrans_subscription_cancelled',
                'http_status' => $httpStatus,
                'payload' => [
                    'order_number' => $locked->order_number,
                    'payment_channel' => $locked->payment_channel,
                    'reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : 'Dibatalkan oleh pemilik usaha untuk mengganti metode pembayaran',
                    'response' => $cancelResponse,
                ],
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Format a decimal string into Indonesian Rupiah currency strictly via bcmath and string manipulation without floats.
     */
    public function formatRupiah(string $amount): string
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
     * Create a pending SaaS bundle subscription and initialize Midtrans Snap or Core API payment details.
     */
    public function checkoutBundle(
        Company $company,
        SaasBundle $bundle,
        int $durationMonths = 1,
        MidtransPaymentMode $paymentMode = MidtransPaymentMode::Snap,
        ?MidtransCoreChannel $coreChannel = null,
        ?string $promoCode = null,
        ?int $userId = null,
    ): SaasSubscription {
        $this->assertValidDuration($durationMonths);

        if (! $bundle->is_active) {
            throw new DomainException("Bundle [{$bundle->name}] is currently inactive.");
        }

        $baseModuleIds = $this->normalizeModuleIds($bundle->module_ids ?? []);

        if ($baseModuleIds === [] && $bundle->slug !== 'starter') {
            throw new DomainException("Bundle [{$bundle->name}] does not contain any modules.");
        }

        $resolvedModuleIds = $baseModuleIds !== []
            ? $this->resolveModulesWithDependencies($baseModuleIds)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->values()->all()
            : [];

        $pricing = $this->catalogPricingService->resolveBundlePricing($bundle, 'id');

        if ($durationMonths === 12) {
            $baseAmount = (string) $pricing['yearly_normal_price'];
            $effectiveAmount = (string) $pricing['yearly_effective_price'];
            $bundlePromoDiscount = (string) $pricing['yearly_promo_discount'];
        } else {
            $baseAmount = bcmul((string) $pricing['monthly_normal_price'], (string) $durationMonths, self::MONEY_SCALE);
            $effectiveAmount = bcmul((string) $pricing['monthly_effective_price'], (string) $durationMonths, self::MONEY_SCALE);
            $bundlePromoDiscount = bcmul((string) $pricing['monthly_promo_discount'], (string) $durationMonths, self::MONEY_SCALE);
        }

        if (bccomp($effectiveAmount, '0.0000', self::MONEY_SCALE) <= 0) {
            throw new InvalidArgumentException('Subscription bundle amount must be greater than zero.');
        }

        return $this->createSubscriptionCheckout(
            company: $company,
            bundle: $bundle,
            moduleIds: $resolvedModuleIds,
            totalAmount: $effectiveAmount,
            durationMonths: $durationMonths,
            itemTitle: "{$bundle->name} ({$durationMonths} Bulan)",
            paymentMode: $paymentMode,
            coreChannel: $coreChannel,
            baseAmount: $baseAmount,
            bundlePromoDiscount: $bundlePromoDiscount,
            promoCode: $promoCode,
            promoItemType: 'bundle',
            promoItemId: (int) $bundle->getKey(),
            userId: $userId,
        );
    }

    /**
     * Create a pending SaaS module subscription including unowned prerequisite dependencies.
     */
    public function checkoutModule(
        Company $company,
        SaasModule $module,
        int $durationMonths = 1,
        MidtransPaymentMode $paymentMode = MidtransPaymentMode::Snap,
        ?MidtransCoreChannel $coreChannel = null,
        ?string $promoCode = null,
        ?int $userId = null,
    ): SaasSubscription {
        $this->assertValidDuration($durationMonths);

        $resolvedModules = $this->resolveModulesWithDependencies([(int) $module->getKey()]);

        /** Charge for the target module plus any required dependency not yet active for the company. */
        $billableModules = $resolvedModules->filter(function (SaasModule $candidate) use ($company, $module): bool {
            if ((int) $candidate->getKey() === (int) $module->getKey()) {
                return true;
            }

            return ! $company->hasActiveModule($candidate->slug);
        })->values();

        $baseTotal = '0.0000';
        $effectiveTotal = '0.0000';
        $promoDiscountTotal = '0.0000';

        foreach ($billableModules as $billableModule) {
            $modPricing = $this->catalogPricingService->resolveModulePricing($billableModule, 'id');

            if ($durationMonths === 12) {
                $baseTotal = bcadd($baseTotal, (string) $modPricing['yearly_normal_price'], self::MONEY_SCALE);
                $effectiveTotal = bcadd($effectiveTotal, (string) $modPricing['yearly_effective_price'], self::MONEY_SCALE);
                $promoDiscountTotal = bcadd($promoDiscountTotal, (string) $modPricing['yearly_promo_discount'], self::MONEY_SCALE);
            } else {
                $baseTotal = bcadd($baseTotal, bcmul((string) $modPricing['monthly_normal_price'], (string) $durationMonths, self::MONEY_SCALE), self::MONEY_SCALE);
                $effectiveTotal = bcadd($effectiveTotal, bcmul((string) $modPricing['monthly_effective_price'], (string) $durationMonths, self::MONEY_SCALE), self::MONEY_SCALE);
                $promoDiscountTotal = bcadd($promoDiscountTotal, bcmul((string) $modPricing['monthly_promo_discount'], (string) $durationMonths, self::MONEY_SCALE), self::MONEY_SCALE);
            }
        }

        if (bccomp($effectiveTotal, '0.0000', self::MONEY_SCALE) <= 0) {
            throw new InvalidArgumentException('Subscription module amount must be greater than zero.');
        }

        $billableModuleIds = $billableModules
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        $itemTitle = $billableModules->count() > 1
            ? "{$module->name} + Dependency ({$durationMonths} Bulan)"
            : "{$module->name} ({$durationMonths} Bulan)";

        return $this->createSubscriptionCheckout(
            company: $company,
            bundle: null,
            moduleIds: $billableModuleIds,
            totalAmount: $effectiveTotal,
            durationMonths: $durationMonths,
            itemTitle: $itemTitle,
            paymentMode: $paymentMode,
            coreChannel: $coreChannel,
            baseAmount: $baseTotal,
            bundlePromoDiscount: $promoDiscountTotal,
            promoCode: $promoCode,
            promoItemType: 'module',
            promoItemId: (int) $module->getKey(),
            userId: $userId,
        );
    }

    /**
     * Persist pending subscription, reserve optional promo code under lockForUpdate(), call Midtrans Snap or Core API, and audit log.
     *
     * @param  array<int, int>  $moduleIds
     */
    private function createSubscriptionCheckout(
        Company $company,
        ?SaasBundle $bundle,
        array $moduleIds,
        string $totalAmount,
        int $durationMonths,
        string $itemTitle,
        MidtransPaymentMode $paymentMode,
        ?MidtransCoreChannel $coreChannel,
        ?string $baseAmount = null,
        string $bundlePromoDiscount = '0.0000',
        ?string $promoCode = null,
        string $promoItemType = 'bundle',
        int $promoItemId = 0,
        ?int $userId = null,
    ): SaasSubscription {
        return DB::transaction(function () use (
            $company,
            $bundle,
            $moduleIds,
            $totalAmount,
            $durationMonths,
            $itemTitle,
            $paymentMode,
            $coreChannel,
            $baseAmount,
            $bundlePromoDiscount,
            $promoCode,
            $promoItemType,
            $promoItemId,
            $userId,
        ): SaasSubscription {
            $credentials = $this->paymentGatewayResolver->resolveForPlatformSubscription();
            $this->assertPaymentModeAndChannelAllowed($paymentMode, $coreChannel);

            $orderNumber = $this->generateUniqueOrderNumber();
            $billingCycle = $durationMonths === 12 ? 'yearly' : 'monthly';
            $paymentChannel = $paymentMode === MidtransPaymentMode::Snap
                ? ($coreChannel?->value ?? 'snap')
                : $coreChannel?->value;

            $subscription = SaasSubscription::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $company->getKey(),
                    'bundle_id' => $bundle?->getKey(),
                    'order_number' => $orderNumber,
                    'module_ids' => $moduleIds,
                    'amount' => $totalAmount,
                    'base_amount' => $baseAmount ?? $totalAmount,
                    'bundle_promo_discount' => $bundlePromoDiscount,
                    'promo_code_discount' => '0.0000',
                    'duration_months' => $durationMonths,
                    'billing_cycle' => $billingCycle,
                    'status' => SubscriptionStatus::Pending,
                    'payment_mode' => $paymentMode,
                    'payment_channel' => $paymentChannel,
                ]);

            $finalPayableAmount = $totalAmount;

            if ($promoCode !== null && trim($promoCode) !== '') {
                $reservation = $this->promoCodeService->reserveRedemption(
                    company: $company,
                    rawCode: $promoCode,
                    itemType: $promoItemType,
                    itemId: $promoItemId,
                    billingCycle: $billingCycle,
                    effectiveBaseAmount: $totalAmount,
                    subscription: $subscription,
                    userId: $userId,
                );

                $finalPayableAmount = $reservation['final_amount'];

                $subscription->update([
                    'promo_code_id' => $reservation['promo_code_id'],
                    'promo_code_snapshot' => $reservation['code'],
                    'promo_code_discount' => $reservation['discount_amount'],
                    'amount' => $finalPayableAmount,
                ]);
            }

            if ($paymentMode === MidtransPaymentMode::Snap) {
                return $this->processSnapCheckout(
                    subscription: $subscription,
                    credentials: $credentials,
                    company: $company,
                    bundle: $bundle,
                    moduleIds: $moduleIds,
                    totalAmount: $finalPayableAmount,
                    itemTitle: $itemTitle,
                    snapChannel: $coreChannel,
                );
            }

            /** @var MidtransCoreChannel $selectedChannel */
            $selectedChannel = $coreChannel;

            return $this->processCoreApiCheckout(
                subscription: $subscription,
                credentials: $credentials,
                company: $company,
                bundle: $bundle,
                moduleIds: $moduleIds,
                totalAmount: $finalPayableAmount,
                itemTitle: $itemTitle,
                coreChannel: $selectedChannel,
            );
        });
    }

    /**
     * Validate that the requested payment mode and Core API channel are permitted by platform settings.
     */
    private function assertPaymentModeAndChannelAllowed(
        MidtransPaymentMode $paymentMode,
        ?MidtransCoreChannel $coreChannel,
    ): void {
        $activeConfig = $this->paymentGatewayResolver->resolvePlatformActiveConfig();
        $displayMode = MidtransDisplayMode::from((string) ($activeConfig['payment_display_mode'] ?? 'both'));

        if ($paymentMode === MidtransPaymentMode::Snap && ! $displayMode->allowsSnap()) {
            throw new DomainException('Midtrans Snap mode is currently disabled by platform settings.');
        }

        if ($paymentMode === MidtransPaymentMode::CoreApi && ! $displayMode->allowsCoreApi()) {
            throw new DomainException('Midtrans Core API mode is currently disabled by platform settings.');
        }

        if ($paymentMode === MidtransPaymentMode::CoreApi && ! $coreChannel instanceof MidtransCoreChannel) {
            throw new InvalidArgumentException('A Midtrans Core API channel is required when using core_api mode.');
        }

        if ($paymentMode === MidtransPaymentMode::Snap && $coreChannel instanceof MidtransCoreChannel) {
            if (! $this->configService->isChannelEnabled($coreChannel->value)) {
                throw new DomainException("Metode pembayaran [{$coreChannel->label()}] sedang tidak diaktifkan oleh pengelola platform.");
            }
        }

        if ($paymentMode === MidtransPaymentMode::CoreApi && $coreChannel instanceof MidtransCoreChannel) {
            $enabledChannels = $activeConfig['enabled_core_channels'] ?? [];

            if (! in_array($coreChannel->value, $enabledChannels, true)) {
                throw new DomainException("Midtrans channel [{$coreChannel->value}] is not enabled.");
            }
        }
    }

    /**
     * Call Midtrans Snap API (/snap/v1/transactions) with optional single-channel constraints and persist token/URL.
     *
     * @param  array<int, int>  $moduleIds
     */
    private function processSnapCheckout(
        SaasSubscription $subscription,
        MidtransCredentials $credentials,
        Company $company,
        ?SaasBundle $bundle,
        array $moduleIds,
        string $totalAmount,
        string $itemTitle,
        ?MidtransCoreChannel $snapChannel = null,
    ): SaasSubscription {
        $platformConfig = $this->configService->getConfig();
        $snapBaseUrl = $platformConfig->snapBaseUrl;
        $expiryMinutes = $platformConfig->paymentExpiryMinutes;
        $now = now();
        $expiresAt = $now->copy()->addMinutes($expiryMinutes);

        $payload = $this->buildCommonTransactionPayload(
            orderNumber: $subscription->order_number,
            company: $company,
            bundle: $bundle,
            moduleIds: $moduleIds,
            totalAmount: $totalAmount,
            itemTitle: $itemTitle,
        );

        $payload['expiry'] = [
            'start_time' => $now->format('Y-m-d H:i:s O'),
            'unit' => 'minutes',
            'duration' => $expiryMinutes,
        ];

        if ($snapChannel instanceof MidtransCoreChannel) {
            $payload['enabled_payments'] = [$snapChannel->toSnapCode()];

            if ($snapChannel === MidtransCoreChannel::MandiriVa) {
                $payload['echannel'] = $snapChannel->toEchannelPayload($subscription->order_number);
            }
        }

        $response = Http::withBasicAuth($credentials->serverKey, '')
            ->acceptJson()
            ->asJson()
            ->timeout(15)
            ->post("{$snapBaseUrl}/transactions", $payload);

        $responseJson = $response->json();

        SaasPaymentLog::query()->create([
            'saas_subscription_id' => $subscription->getKey(),
            'trx_order_id' => null,
            'gateway_owner' => GatewayOwner::Platform,
            'event' => $response->successful() ? 'snap_checkout_created' : 'snap_checkout_failed',
            'http_status' => $response->status(),
            'payload' => [
                'request' => $payload,
                'response' => is_array($responseJson) ? $responseJson : ['raw_body' => $response->body()],
            ],
        ]);

        if ($response->failed() || ! is_array($responseJson)) {
            throw new RuntimeException("Midtrans Snap API request failed with HTTP {$response->status()}.");
        }

        $snapToken = trim((string) ($responseJson['token'] ?? ''));
        $redirectUrl = trim((string) ($responseJson['redirect_url'] ?? ''));

        if ($snapToken === '' || $redirectUrl === '') {
            throw new RuntimeException('Midtrans Snap API response did not include token and redirect_url.');
        }

        $subscription->update([
            'midtrans_snap_token' => $snapToken,
            'payment_url' => $redirectUrl,
            'payment_expires_at' => $expiresAt,
        ]);

        return $subscription->refresh();
    }

    /**
     * Call Midtrans Core API (/v2/charge) for QRIS or bank VA and persist direct payment instructions.
     *
     * @param  array<int, int>  $moduleIds
     */
    private function processCoreApiCheckout(
        SaasSubscription $subscription,
        MidtransCredentials $credentials,
        Company $company,
        ?SaasBundle $bundle,
        array $moduleIds,
        string $totalAmount,
        string $itemTitle,
        MidtransCoreChannel $coreChannel,
    ): SaasSubscription {
        $coreBaseUrl = $this->paymentGatewayResolver->resolveCoreBaseUrl($credentials->isProduction);
        $payload = $this->buildCommonTransactionPayload(
            orderNumber: $subscription->order_number,
            company: $company,
            bundle: $bundle,
            moduleIds: $moduleIds,
            totalAmount: $totalAmount,
            itemTitle: $itemTitle,
        );

        $payload = array_merge($payload, $coreChannel->toCoreApiPayload($subscription->order_number));

        $response = Http::withBasicAuth($credentials->serverKey, '')
            ->acceptJson()
            ->asJson()
            ->timeout(15)
            ->post("{$coreBaseUrl}/charge", $payload);

        $responseJson = $response->json();
        $midtransStatusCode = is_array($responseJson) ? (int) ($responseJson['status_code'] ?? $response->status()) : $response->status();
        $isSuccess = $response->successful() && is_array($responseJson) && $midtransStatusCode < 400;

        SaasPaymentLog::query()->create([
            'saas_subscription_id' => $subscription->getKey(),
            'trx_order_id' => null,
            'gateway_owner' => GatewayOwner::Platform,
            'event' => $isSuccess ? 'core_api_checkout_created' : 'core_api_checkout_failed',
            'http_status' => $response->status(),
            'payload' => [
                'request' => $payload,
                'response' => is_array($responseJson) ? $responseJson : ['raw_body' => $response->body()],
            ],
        ]);

        if (! $isSuccess) {
            throw new RuntimeException("Midtrans Core API charge failed with HTTP {$response->status()}.");
        }

        $expiresAt = $this->parseExpiryTimestamp($responseJson['expiry_time'] ?? null);

        if (in_array($coreChannel, [MidtransCoreChannel::Qris, MidtransCoreChannel::Gopay, MidtransCoreChannel::ShopeePay], true)) {
            $qrisUrl = $this->extractActionUrl($responseJson, 'generate-qr-code')
                ?? $this->extractActionUrl($responseJson, 'deeplink-redirect');
            $qrisString = trim((string) ($responseJson['qr_string'] ?? ''));

            if ($qrisString === '' && $qrisUrl !== null) {
                $qrisString = $qrisUrl;
            }

            if ($qrisString === '') {
                throw new RuntimeException('Midtrans Core API QRIS response did not include qr_string or QR code URL.');
            }

            $subscription->update([
                'qris_string' => $qrisString,
                'qris_url' => $qrisUrl,
                'payment_url' => $qrisUrl,
                'payment_expires_at' => $expiresAt,
            ]);

            return $subscription->refresh();
        }

        [$vaBank, $vaNumber] = $this->extractVirtualAccountDetails($responseJson, $coreChannel);

        if ($vaNumber === '') {
            throw new RuntimeException('Midtrans Core API Virtual Account response did not include a VA number.');
        }

        $subscription->update([
            'va_bank' => $vaBank,
            'va_number' => $vaNumber,
            'payment_expires_at' => $expiresAt,
        ]);

        return $subscription->refresh();
    }

    /**
     * Build the common Midtrans transaction_details, item_details, and customer_details payload.
     *
     * @param  array<int, int>  $moduleIds
     * @return array<string, mixed>
     */
    private function buildCommonTransactionPayload(
        string $orderNumber,
        Company $company,
        ?SaasBundle $bundle,
        array $moduleIds,
        string $totalAmount,
        string $itemTitle,
    ): array {
        $grossAmount = (int) bcadd($totalAmount, '0', 0);
        $owner = $company->users()->wherePivot('is_owner', true)->first();

        return [
            'transaction_details' => [
                'order_id' => $orderNumber,
                'gross_amount' => $grossAmount,
            ],
            'item_details' => [
                [
                    'id' => $bundle instanceof SaasBundle ? 'BUNDLE-'.$bundle->slug : 'MOD-'.implode('-', $moduleIds),
                    'price' => $grossAmount,
                    'quantity' => 1,
                    'name' => Str::limit($itemTitle, 50, ''),
                ],
            ],
            'customer_details' => [
                'first_name' => Str::limit($company->name, 50, ''),
                'email' => $owner?->email ?? 'billing@'.$company->slug.'.local',
            ],
        ];
    }

    /**
     * Extract bank code and virtual account number from standard Midtrans bank_transfer or Permata responses.
     *
     * @param  array<string, mixed>  $responseJson
     * @return array{0: string, 1: string}
     */
    private function extractVirtualAccountDetails(array $responseJson, MidtransCoreChannel $channel): array
    {
        $vaNumbers = $responseJson['va_numbers'] ?? null;

        if (is_array($vaNumbers) && isset($vaNumbers[0]) && is_array($vaNumbers[0])) {
            $bank = strtolower(trim((string) ($vaNumbers[0]['bank'] ?? $channel->vaBankCode() ?? '')));
            $number = trim((string) ($vaNumbers[0]['va_number'] ?? ''));

            if ($number !== '') {
                return [$bank, $number];
            }
        }

        $permataVa = trim((string) ($responseJson['permata_va_number'] ?? ''));

        if ($permataVa !== '') {
            return ['permata', $permataVa];
        }

        $mandiriBillKey = trim((string) ($responseJson['bill_key'] ?? ''));

        if ($mandiriBillKey !== '') {
            $billerCode = trim((string) ($responseJson['biller_code'] ?? ''));

            return ['mandiri', $billerCode !== '' ? "{$billerCode}-{$mandiriBillKey}" : $mandiriBillKey];
        }

        return [strtolower((string) ($channel->vaBankCode() ?? '')), ''];
    }

    /**
     * Extract a named action URL (e.g. generate-qr-code) from Midtrans Core API actions array.
     *
     * @param  array<string, mixed>  $responseJson
     */
    private function extractActionUrl(array $responseJson, string $actionName): ?string
    {
        $actions = $responseJson['actions'] ?? null;

        if (! is_array($actions)) {
            return null;
        }

        foreach ($actions as $action) {
            if (! is_array($action)) {
                continue;
            }

            if (($action['name'] ?? null) === $actionName && is_string($action['url'] ?? null) && trim($action['url']) !== '') {
                return trim($action['url']);
            }
        }

        return null;
    }

    /**
     * Parse Midtrans expiry_time timestamp safely or default to 24 hours from now.
     */
    private function parseExpiryTimestamp(mixed $expiryTime): CarbonInterface
    {
        if (is_string($expiryTime) && trim($expiryTime) !== '') {
            try {
                return Carbon::parse($expiryTime);
            } catch (Throwable) {
                return now()->addHours(24);
            }
        }

        return now()->addHours(24);
    }

    /**
     * Ensure subscription checkout duration is a valid positive month count.
     */
    private function assertValidDuration(int $durationMonths): void
    {
        if ($durationMonths < 1 || $durationMonths > self::MAX_DURATION_MONTHS) {
            throw new InvalidArgumentException('Subscription duration must be between 1 and 60 months.');
        }
    }

    /**
     * Normalize raw module IDs into a deduplicated integer array.
     *
     * @param  array<int, mixed>  $rawIds
     * @return array<int, int>
     */
    private function normalizeModuleIds(array $rawIds): array
    {
        return array_values(array_unique(array_map(
            static fn (mixed $id): int => (int) $id,
            array_filter($rawIds, static fn (mixed $id): bool => is_numeric($id) && (int) $id > 0),
        )));
    }

    /**
     * Resolve target modules along with all recursive required_modules dependencies.
     *
     * @param  array<int, int>  $targetIds
     * @return Collection<int, SaasModule>
     */
    private function resolveModulesWithDependencies(array $targetIds): Collection
    {
        $selectedModules = SaasModule::query()
            ->whereIn('id', $targetIds)
            ->get()
            ->keyBy('id');

        if ($selectedModules->count() !== count($targetIds)) {
            throw new DomainException('One or more requested SaaS modules do not exist.');
        }

        $queue = $selectedModules->values()->all();

        while ($queue !== []) {
            /** @var SaasModule $current */
            $current = array_shift($queue);
            $requiredSlugs = is_array($current->required_modules) ? $current->required_modules : [];

            if ($requiredSlugs === []) {
                continue;
            }

            $dependencies = SaasModule::query()
                ->whereIn('slug', $requiredSlugs)
                ->get();

            if ($dependencies->count() !== count(array_unique($requiredSlugs))) {
                throw new DomainException("Missing required dependency module for '{$current->slug}'.");
            }

            foreach ($dependencies as $dependency) {
                if ($selectedModules->has($dependency->getKey())) {
                    continue;
                }

                $selectedModules->put($dependency->getKey(), $dependency);
                $queue[] = $dependency;
            }
        }

        return $selectedModules->values();
    }

    /**
     * Generate a collision-free subscription order number prefixed with SUB-.
     */
    private function generateUniqueOrderNumber(): string
    {
        $datePrefix = now()->format('Ymd');

        do {
            $candidate = 'SUB-'.$datePrefix.'-'.Str::upper(Str::random(6));
            $exists = SaasSubscription::query()
                ->withoutGlobalScope('company')
                ->where('order_number', $candidate)
                ->exists();
        } while ($exists);

        return $candidate;
    }

    /**
     * Build a pure bcmath checkout preview array for a SaaS bundle.
     *
     * @return array{
     *     item_type: string,
     *     item_id: int,
     *     item_name: string,
     *     item_description: string,
     *     included_module_names: list<string>,
     *     billing_cycle: string,
     *     billing_cycle_label: string,
     *     duration_months: int,
     *     subtotal_raw: string,
     *     discount_raw: string,
     *     total_raw: string,
     *     subtotal_formatted: string,
     *     discount_formatted: string,
     *     has_discount: bool,
     *     total_formatted: string,
     *     savings_percent: int,
     *     savings_badge: string|null,
     *     effective_from_formatted: string,
     *     effective_until_formatted: string,
     *     effective_period_text: string
     * }
     */
    private function buildBundlePreview(
        Company $company,
        SaasBundle $bundle,
        string $billingCycle,
        string $cycleLabel,
        int $durationMonths,
    ): array {
        $baseModuleIds = $this->normalizeModuleIds($bundle->module_ids ?? []);
        $resolvedModules = $baseModuleIds !== []
            ? $this->resolveModulesWithDependencies($baseModuleIds)
            : collect();

        $pricing = $this->catalogPricingService->resolveBundlePricing($bundle, 'id');
        $includedNames = $pricing['feature_labels'] !== []
            ? $pricing['feature_labels']
            : ($resolvedModules->isNotEmpty()
                ? $resolvedModules->pluck('name')->map(static fn (mixed $name): string => (string) $name)->values()->all()
                : self::STARTER_CORE_FEATURES);

        if ($billingCycle === 'yearly') {
            $subtotalRaw = (string) $pricing['yearly_list_price'];
            $effectiveBaseRaw = (string) $pricing['yearly_effective_price'];
            $bundlePromoDiscountRaw = (string) $pricing['yearly_promo_discount'];
            $discountRaw = (string) $pricing['yearly_savings_amount'];
            $savingsPercent = (int) $pricing['yearly_savings_percent'];
            $hasBundlePromo = (bool) $pricing['has_active_yearly_promo'];
        } else {
            $subtotalRaw = (string) $pricing['monthly_normal_price'];
            $effectiveBaseRaw = (string) $pricing['monthly_effective_price'];
            $bundlePromoDiscountRaw = (string) $pricing['monthly_promo_discount'];
            $discountRaw = $bundlePromoDiscountRaw;
            $savingsPercent = $this->calculateSavingsPercent($subtotalRaw, $discountRaw);
            $hasBundlePromo = (bool) $pricing['has_active_monthly_promo'];
        }

        $targetModuleIds = $resolvedModules->pluck('id')->map(static fn (mixed $id): int => (int) $id)->values()->all();
        [$effectiveFrom, $effectiveUntil, $periodText] = $this->calculatePreviewValidityPeriod($company, $targetModuleIds, $durationMonths);
        $hasDiscount = bccomp($discountRaw, '0.0000', self::MONEY_SCALE) > 0;
        $discountFormatted = $this->formatRupiah($discountRaw);

        return [
            'item_type' => 'bundle',
            'item_id' => (int) $bundle->getKey(),
            'item_name' => "Paket {$pricing['name']}",
            'item_description' => (string) ($pricing['description'] ?: $this->resolveBundleDescription($bundle->slug)),
            'included_module_names' => $includedNames,
            'billing_cycle' => $billingCycle,
            'billing_cycle_label' => $cycleLabel,
            'duration_months' => $durationMonths,
            'subtotal_raw' => $subtotalRaw,
            'discount_raw' => $discountRaw,
            'bundle_promo_discount_raw' => $bundlePromoDiscountRaw,
            'has_bundle_promo' => $hasBundlePromo,
            'promo_badge' => $pricing['promo_badge'],
            'effective_base_raw' => $effectiveBaseRaw,
            'total_raw' => $effectiveBaseRaw,
            'subtotal_formatted' => $this->formatRupiah($subtotalRaw),
            'discount_formatted' => $discountFormatted,
            'discount_label' => $billingCycle === 'yearly'
                ? "Diskon Tahunan ({$savingsPercent}%)"
                : ($pricing['promo_badge'] ? "Promo {$pricing['promo_badge']}" : 'Diskon Promo Paket'),
            'has_discount' => $hasDiscount,
            'total_formatted' => $this->formatRupiah($effectiveBaseRaw),
            'savings_percent' => $savingsPercent,
            'savings_badge' => $hasDiscount && $savingsPercent > 0
                ? "Hemat {$savingsPercent}% ({$discountFormatted})"
                : null,
            'effective_from_formatted' => $effectiveFrom,
            'effective_until_formatted' => $effectiveUntil,
            'effective_period_text' => $periodText,
        ];
    }

    /**
     * Build a pure bcmath checkout preview array for an individual add-on SaaS module.
     *
     * @return array<string, mixed>
     */
    private function buildModulePreview(
        Company $company,
        SaasModule $module,
        string $billingCycle,
        string $cycleLabel,
        int $durationMonths,
    ): array {
        $resolvedModules = $this->resolveModulesWithDependencies([(int) $module->getKey()]);

        $billableModules = $resolvedModules->filter(function (SaasModule $candidate) use ($company, $module): bool {
            if ((int) $candidate->getKey() === (int) $module->getKey()) {
                return true;
            }

            return ! $company->hasActiveModule($candidate->slug);
        })->values();

        $subtotalRaw = '0.0000';
        $effectiveBaseRaw = '0.0000';
        $bundlePromoDiscountRaw = '0.0000';

        foreach ($billableModules as $billableModule) {
            $modPricing = $this->catalogPricingService->resolveModulePricing($billableModule, 'id');

            if ($billingCycle === 'yearly') {
                $subtotalRaw = bcadd($subtotalRaw, (string) $modPricing['yearly_list_price'], self::MONEY_SCALE);
                $effectiveBaseRaw = bcadd($effectiveBaseRaw, (string) $modPricing['yearly_effective_price'], self::MONEY_SCALE);
                $bundlePromoDiscountRaw = bcadd($bundlePromoDiscountRaw, (string) $modPricing['yearly_promo_discount'], self::MONEY_SCALE);
            } else {
                $subtotalRaw = bcadd($subtotalRaw, (string) $modPricing['monthly_normal_price'], self::MONEY_SCALE);
                $effectiveBaseRaw = bcadd($effectiveBaseRaw, (string) $modPricing['monthly_effective_price'], self::MONEY_SCALE);
                $bundlePromoDiscountRaw = bcadd($bundlePromoDiscountRaw, (string) $modPricing['monthly_promo_discount'], self::MONEY_SCALE);
            }
        }

        $discountRaw = bccomp($subtotalRaw, $effectiveBaseRaw, self::MONEY_SCALE) > 0
            ? bcsub($subtotalRaw, $effectiveBaseRaw, self::MONEY_SCALE)
            : '0.0000';
        $savingsPercent = $this->calculateSavingsPercent($subtotalRaw, $discountRaw);
        $hasDiscount = bccomp($discountRaw, '0.0000', self::MONEY_SCALE) > 0;
        $discountFormatted = $this->formatRupiah($discountRaw);

        $targetPricing = $this->catalogPricingService->resolveModulePricing($module, 'id');

        $includedNames = $billableModules
            ->pluck('name')
            ->map(static fn (mixed $name): string => (string) $name)
            ->values()
            ->all();

        $targetModuleIds = $billableModules
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        [$effectiveFrom, $effectiveUntil, $periodText] = $this->calculatePreviewValidityPeriod($company, $targetModuleIds, $durationMonths);

        return [
            'item_type' => 'module',
            'item_id' => (int) $module->getKey(),
            'item_name' => (string) $targetPricing['name'],
            'item_description' => (string) ($targetPricing['description'] ?: $this->resolveModuleDescription($module->slug)),
            'included_module_names' => $includedNames,
            'billing_cycle' => $billingCycle,
            'billing_cycle_label' => $cycleLabel,
            'duration_months' => $durationMonths,
            'subtotal_raw' => $subtotalRaw,
            'discount_raw' => $discountRaw,
            'bundle_promo_discount_raw' => $bundlePromoDiscountRaw,
            'has_bundle_promo' => bccomp($bundlePromoDiscountRaw, '0.0000', self::MONEY_SCALE) > 0,
            'promo_badge' => null,
            'effective_base_raw' => $effectiveBaseRaw,
            'total_raw' => $effectiveBaseRaw,
            'subtotal_formatted' => $this->formatRupiah($subtotalRaw),
            'discount_formatted' => $discountFormatted,
            'discount_label' => $billingCycle === 'yearly' ? "Diskon Tahunan ({$savingsPercent}%)" : 'Diskon Promo Modul',
            'has_discount' => $hasDiscount,
            'total_formatted' => $this->formatRupiah($effectiveBaseRaw),
            'savings_percent' => $savingsPercent,
            'savings_badge' => $hasDiscount && $savingsPercent > 0 ? "Hemat {$savingsPercent}% ({$discountFormatted})" : null,
            'effective_from_formatted' => $effectiveFrom,
            'effective_until_formatted' => $effectiveUntil,
            'effective_period_text' => $periodText,
        ];
    }

    /**
     * Evaluate and merge optional promo code deduction fields into a checkout preview payload.
     *
     * @param  array<string, mixed>  $preview
     * @return array<string, mixed>
     */
    private function applyPromoCodeToPreview(Company $company, array $preview, ?string $promoCode): array
    {
        $defaults = [
            'promo_code_applied' => false,
            'promo_code' => null,
            'promo_code_name' => null,
            'promo_code_summary_label' => null,
            'promo_code_discount_raw' => '0.0000',
            'promo_code_discount_formatted' => $this->formatRupiah('0.0000'),
            'promo_code_error' => null,
        ];

        if ($promoCode === null || trim($promoCode) === '') {
            return array_merge($preview, $defaults);
        }

        $evaluation = $this->promoCodeService->validateAndCalculate(
            company: $company,
            rawCode: $promoCode,
            itemType: (string) $preview['item_type'],
            itemId: (int) $preview['item_id'],
            billingCycle: (string) $preview['billing_cycle'],
            effectiveBaseAmount: (string) $preview['effective_base_raw'],
        );

        if (! $evaluation['valid']) {
            return array_merge($preview, $defaults, [
                'promo_code_error' => $evaluation['error'],
            ]);
        }

        return array_merge($preview, [
            'promo_code_applied' => true,
            'promo_code' => $evaluation['code'],
            'promo_code_name' => $evaluation['name'],
            'promo_code_summary_label' => $evaluation['summary_label'],
            'promo_code_discount_raw' => $evaluation['discount_amount'],
            'promo_code_discount_formatted' => $evaluation['discount_formatted'],
            'promo_code_error' => null,
            'total_raw' => $evaluation['final_amount'],
            'total_formatted' => $evaluation['final_formatted'],
        ]);
    }

    /**
     * Estimate effective start and end dates for a previewed renewal or new subscription in the tenant's timezone.
     *
     * @param  array<int, int>  $targetModuleIds
     * @return array{0: string, 1: string, 2: string}
     */
    private function calculatePreviewValidityPeriod(Company $company, array $targetModuleIds, int $durationMonths): array
    {
        $timezone = $this->paymentGatewayResolver->resolveTenantTimezone($company);
        $now = now()->timezone($timezone);
        $effectiveStart = $now->copy();

        if ($targetModuleIds !== []) {
            $paidEntitlements = CompanyModule::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->whereIn('module_id', $targetModuleIds)
                ->where('is_active', true)
                ->where('is_trial', false)
                ->where('status', CompanyModuleStatus::Active->value)
                ->whereNotNull('expires_at')
                ->where('expires_at', '>', $now)
                ->get();

            /** Start extension from the earliest active paid expiry when renewing all covered modules. */
            if ($paidEntitlements->count() === count($targetModuleIds)) {
                /** @var Carbon|null $earliestPaidExpiry */
                $earliestPaidExpiry = $paidEntitlements->pluck('expires_at')->sort()->first();

                if ($earliestPaidExpiry instanceof Carbon && $earliestPaidExpiry->isFuture()) {
                    $effectiveStart = $earliestPaidExpiry->copy()->timezone($timezone);
                }
            }
        }

        $effectiveEnd = $effectiveStart->copy()->addMonthsNoOverflow($durationMonths);
        $fromFormatted = $effectiveStart->copy()->locale('id')->translatedFormat('d M Y');
        $untilFormatted = $effectiveEnd->copy()->locale('id')->translatedFormat('d M Y');

        return [
            $fromFormatted,
            $untilFormatted,
            "Mulai {$fromFormatted} s/d {$untilFormatted}",
        ];
    }

    /**
     * Compute rounded integer savings percentage purely with bcmath without floating-point arithmetic.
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
     * Resolve a Direct-to-Channel payment slug (including Midtrans aliases like echannel) to MidtransCoreChannel.
     */
    private function resolveDirectPaymentChannel(string $paymentChannel): MidtransCoreChannel
    {
        $normalized = strtolower(trim($paymentChannel));

        if ($normalized === 'echannel') {
            return MidtransCoreChannel::MandiriVa;
        }

        if ($normalized === 'other_qris') {
            return MidtransCoreChannel::Qris;
        }

        $channel = MidtransCoreChannel::tryFrom($normalized);

        if (! $channel instanceof MidtransCoreChannel) {
            throw new InvalidArgumentException("Metode pembayaran [{$paymentChannel}] tidak didukung.");
        }

        return $channel;
    }

    /**
     * Return a concise Indonesian summary description for a SaaS bundle slug.
     */
    private function resolveBundleDescription(string $slug): string
    {
        return match ($slug) {
            'starter' => 'Fondasi operasional penjualan, pembelian, kontak, dan manajemen staf untuk bisnis yang baru mulai.',
            'pro' => 'Lengkap dengan pembukuan akuntansi double-entry otomatis dan pengelolaan stok gudang real-time.',
            'elite' => 'Solusi all-in-one mencakup Akuntansi, Inventori Gudang, dan Kasir POS terintegrasi penuh.',
            default => 'Paket langganan terpadu untuk mendukung operasional bisnis Anda.',
        };
    }

    /**
     * Return a concise Indonesian benefit description for a SaaS add-on module slug.
     */
    private function resolveModuleDescription(string $slug): string
    {
        return match ($slug) {
            'accounting' => 'Jurnal otomatis double-entry, Kas & Bank, Laba Rugi, Neraca, dan laporan Arus Kas.',
            'inventory' => 'Kontrol stok multi-gudang real-time, kartu pergerakan stok, dan penyesuaian stok.',
            'pos' => 'Layar Kasir POS cepat, manajemen shift kasir, cetak struk, dan pembayaran QRIS/Midtrans.',
            default => 'Modul tambahan untuk memperluas kemampuan operasional ruang kerja perusahaan Anda.',
        };
    }
}
