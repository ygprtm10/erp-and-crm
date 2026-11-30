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
use Modules\Platform\Enums\GatewayOwner;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransDisplayMode;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\SubscriptionStatus;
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

    /**
     * Inject the Platform PaymentGatewayResolver for Platform Midtrans credentials, config, and endpoints.
     */
    public function __construct(
        private readonly PaymentGatewayResolver $paymentGatewayResolver,
    ) {}

    /**
     * Create a pending SaaS bundle subscription and initialize Midtrans Snap or Core API payment details.
     */
    public function checkoutBundle(
        Company $company,
        SaasBundle $bundle,
        int $durationMonths = 1,
        MidtransPaymentMode $paymentMode = MidtransPaymentMode::Snap,
        ?MidtransCoreChannel $coreChannel = null,
    ): SaasSubscription {
        $this->assertValidDuration($durationMonths);

        if (! $bundle->is_active) {
            throw new DomainException("Bundle [{$bundle->name}] is currently inactive.");
        }

        $baseModuleIds = $this->normalizeModuleIds($bundle->module_ids ?? []);

        if ($baseModuleIds === []) {
            throw new DomainException("Bundle [{$bundle->name}] does not contain any modules.");
        }

        $resolvedModules = $this->resolveModulesWithDependencies($baseModuleIds);
        $resolvedModuleIds = $resolvedModules->pluck('id')->map(static fn (mixed $id): int => (int) $id)->values()->all();

        /** Use discounted annual price for 12-month bundle checkout when configured, else monthly x months. */
        $annualPrice = bcadd((string) $bundle->annual_price, '0', self::MONEY_SCALE);
        $monthlyPrice = bcadd((string) $bundle->monthly_price, '0', self::MONEY_SCALE);

        $totalAmount = ($durationMonths === 12 && bccomp($annualPrice, '0.0000', self::MONEY_SCALE) > 0)
            ? $annualPrice
            : bcmul($monthlyPrice, (string) $durationMonths, self::MONEY_SCALE);

        if (bccomp($totalAmount, '0.0000', self::MONEY_SCALE) <= 0) {
            throw new InvalidArgumentException('Subscription bundle amount must be greater than zero.');
        }

        return $this->createSubscriptionCheckout(
            company: $company,
            bundle: $bundle,
            moduleIds: $resolvedModuleIds,
            totalAmount: $totalAmount,
            durationMonths: $durationMonths,
            itemTitle: "{$bundle->name} ({$durationMonths} Bulan)",
            paymentMode: $paymentMode,
            coreChannel: $coreChannel,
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

        $monthlyTotal = '0.0000';
        foreach ($billableModules as $billableModule) {
            $monthlyTotal = bcadd(
                $monthlyTotal,
                bcadd((string) $billableModule->monthly_price, '0', self::MONEY_SCALE),
                self::MONEY_SCALE,
            );
        }

        $totalAmount = bcmul($monthlyTotal, (string) $durationMonths, self::MONEY_SCALE);

        if (bccomp($totalAmount, '0.0000', self::MONEY_SCALE) <= 0) {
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
            totalAmount: $totalAmount,
            durationMonths: $durationMonths,
            itemTitle: $itemTitle,
            paymentMode: $paymentMode,
            coreChannel: $coreChannel,
        );
    }

    /**
     * Persist pending subscription, validate platform mode/channel, call Midtrans Snap or Core API, and audit log.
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
        ): SaasSubscription {
            $credentials = $this->paymentGatewayResolver->resolveForPlatformSubscription();
            $this->assertPaymentModeAndChannelAllowed($paymentMode, $coreChannel);

            $orderNumber = $this->generateUniqueOrderNumber();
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
                    'duration_months' => $durationMonths,
                    'status' => SubscriptionStatus::Pending,
                    'payment_mode' => $paymentMode,
                    'payment_channel' => $paymentChannel,
                ]);

            if ($paymentMode === MidtransPaymentMode::Snap) {
                return $this->processSnapCheckout(
                    subscription: $subscription,
                    credentials: $credentials,
                    company: $company,
                    bundle: $bundle,
                    moduleIds: $moduleIds,
                    totalAmount: $totalAmount,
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
                totalAmount: $totalAmount,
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

        if ($coreChannel instanceof MidtransCoreChannel) {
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
        $snapBaseUrl = $this->paymentGatewayResolver->resolveSnapBaseUrl($credentials->isProduction);
        $payload = $this->buildCommonTransactionPayload(
            orderNumber: $subscription->order_number,
            company: $company,
            bundle: $bundle,
            moduleIds: $moduleIds,
            totalAmount: $totalAmount,
            itemTitle: $itemTitle,
        );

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

        if ($coreChannel === MidtransCoreChannel::Qris || $coreChannel === MidtransCoreChannel::Gopay) {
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
}
