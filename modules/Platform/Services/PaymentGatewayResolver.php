<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use App\Models\Company;
use Carbon\CarbonInterface;
use DateTimeZone;
use DomainException;
use Modules\Platform\Data\MidtransCredentials;
use Modules\Platform\Enums\GatewayOwner;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\PaymentGatewayMode;
use Modules\Platform\Models\CompanySetting;

/**
 * Resolves tenant-owned BYOG Midtrans credentials for customer transactions and Platform credentials exclusively for SaaS billing.
 */
class PaymentGatewayResolver
{
    /**
     * Inject PlatformPaymentSettingService for SaaS subscription Midtrans resolution and endpoint URLs.
     */
    public function __construct(
        private readonly PlatformPaymentSettingService $platformPaymentSettingService,
    ) {}

    /**
     * Resolve tenant-owned BYOG Midtrans credentials for customer transactions; never falls back to Platform keys.
     */
    public function resolveForCompany(Company $company): MidtransCredentials
    {
        /** Bypass tenant global scope so resolution works in webhooks, queues, and admin actions. */
        $settings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->first();

        if (! $settings instanceof CompanySetting || $settings->payment_gateway_mode !== PaymentGatewayMode::OwnMidtrans) {
            throw new DomainException('Midtrans BYOG (own_midtrans) belum diaktifkan untuk tenant ini.');
        }

        return $this->buildTenantCredentials($settings);
    }

    /**
     * Resolve the tenant's BYOG Direct-to-Channel Snap configuration and enabled payment channels.
     *
     * @return array{
     *     is_own_midtrans: bool,
     *     payment_mode: MidtransPaymentMode,
     *     enabled_channels: list<string>
     * }
     */
    public function resolveTenantByogConfig(Company $company): array
    {
        $settings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->first();

        if (! $settings instanceof CompanySetting) {
            return [
                'is_own_midtrans' => false,
                'payment_mode' => MidtransPaymentMode::Snap,
                'enabled_channels' => CompanySetting::DEFAULT_TENANT_CHANNELS,
                'expiry_minutes' => CompanySetting::DEFAULT_MIDTRANS_EXPIRY_MINUTES,
            ];
        }

        return [
            'is_own_midtrans' => $settings->payment_gateway_mode === PaymentGatewayMode::OwnMidtrans,
            'payment_mode' => MidtransPaymentMode::Snap,
            'enabled_channels' => $settings->resolvedEnabledCoreChannels(),
            'expiry_minutes' => $settings->resolvedMidtransExpiryMinutes(),
        ];
    }

    /**
     * Resolve Platform-owned Midtrans credentials used exclusively for SaaS subscription checkouts (SUB-...).
     */
    public function resolveForPlatformSubscription(): MidtransCredentials
    {
        $activeConfig = $this->platformPaymentSettingService->resolveActiveConfig();
        $serverKey = trim((string) ($activeConfig['server_key'] ?? ''));

        if ($serverKey === '') {
            throw new DomainException('Platform Midtrans server key is not configured.');
        }

        if (! (bool) ($activeConfig['is_active'] ?? $activeConfig['is_enabled'] ?? false)) {
            throw new DomainException('Platform Midtrans payment gateway is currently disabled.');
        }

        return new MidtransCredentials(
            gatewayOwner: GatewayOwner::Platform,
            isProduction: (bool) ($activeConfig['is_production'] ?? false),
            merchantId: $activeConfig['merchant_id'] ?? null,
            serverKey: $serverKey,
            clientKey: (string) ($activeConfig['client_key'] ?? ''),
        );
    }

    /**
     * Return the full effective Platform Midtrans configuration for SaaS subscriptions resolved from DB or config fallback.
     *
     * @return array{
     *     is_enabled: bool,
     *     environment: string,
     *     is_production: bool,
     *     merchant_id: string|null,
     *     client_key: string|null,
     *     server_key: string|null,
     *     snap_base_url: string,
     *     core_api_base_url: string,
     *     snap_js_url: string,
     *     payment_display_mode: string,
     *     default_payment_mode: string,
     *     enabled_core_channels: list<string>
     * }
     */
    public function resolvePlatformActiveConfig(): array
    {
        return $this->platformPaymentSettingService->resolveActiveConfig();
    }

    /**
     * Resolve the Midtrans Snap API base URL for sandbox or production mode.
     */
    public function resolveSnapBaseUrl(bool $isProduction): string
    {
        return $this->platformPaymentSettingService->resolveSnapBaseUrl($isProduction);
    }

    /**
     * Resolve the Midtrans Core API base URL for sandbox or production mode.
     */
    public function resolveCoreBaseUrl(bool $isProduction): string
    {
        return $this->platformPaymentSettingService->resolveCoreApiBaseUrl($isProduction);
    }

    /**
     * Resolve the effective IANA timezone configured for the company (falling back to Asia/Jakarta).
     */
    public function resolveTenantTimezone(Company $company): string
    {
        $configured = trim((string) (CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->value('timezone') ?? ''));

        if ($configured !== '' && in_array($configured, DateTimeZone::listIdentifiers(), true)) {
            return $configured;
        }

        $appTimezone = trim((string) config('app.timezone', 'Asia/Jakarta'));

        if ($appTimezone !== '' && $appTimezone !== 'UTC' && in_array($appTimezone, DateTimeZone::listIdentifiers(), true)) {
            return $appTimezone;
        }

        return 'Asia/Jakarta';
    }

    /**
     * Format an expiry or payment timestamp in the tenant's local timezone with timezone abbreviation (e.g. WIB).
     */
    public function formatDateTimeForCompany(Company $company, ?CarbonInterface $dateTime, string $fallback = '-'): string
    {
        if (! $dateTime instanceof CarbonInterface) {
            return $fallback;
        }

        $timezone = $this->resolveTenantTimezone($company);

        return $dateTime->copy()->timezone($timezone)->translatedFormat('d M Y, H:i T');
    }

    /**
     * Validate and construct tenant-owned BYOG Midtrans credentials from company settings.
     */
    private function buildTenantCredentials(CompanySetting $settings): MidtransCredentials
    {
        $serverKey = (string) ($settings->midtrans_server_key ?? '');
        $clientKey = (string) ($settings->midtrans_client_key ?? '');

        if (trim($serverKey) === '' || trim($clientKey) === '') {
            throw new DomainException('Kredensial Midtrans BYOG milik tenant (server key & client key) belum lengkap.');
        }

        return new MidtransCredentials(
            gatewayOwner: GatewayOwner::Tenant,
            isProduction: (bool) $settings->midtrans_is_production,
            merchantId: $settings->midtrans_merchant_id,
            serverKey: $serverKey,
            clientKey: $clientKey,
        );
    }
}
