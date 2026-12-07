<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use Modules\Platform\Data\PlatformPaymentConfigData;
use Modules\Platform\Enums\MidtransEnvironment;
use Modules\Platform\Models\PlatformPaymentSetting;

/**
 * Single source of truth for reading, diagnosing, and updating Platform Midtrans SaaS billing configuration.
 */
class PlatformPaymentConfigService
{
    /**
     * Canonical Direct-to-Channel Midtrans Platform channels supported for SUB-... checkout.
     *
     * @var list<string>
     */
    public const STANDARD_DIRECT_CHANNELS = [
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
     * Inject the underlying encrypted PlatformPaymentSettingService persistence layer.
     */
    public function __construct(
        private readonly PlatformPaymentSettingService $settingService,
    ) {}

    /**
     * Return a sanitized PlatformPaymentConfigData DTO (client_key public only; server_key is never exposed).
     */
    public function getConfig(): PlatformPaymentConfigData
    {
        $resolved = $this->settingService->resolveActiveConfig();
        $serverKey = trim((string) ($resolved['server_key'] ?? ''));

        return new PlatformPaymentConfigData(
            isActive: (bool) ($resolved['is_active'] ?? $resolved['is_enabled'] ?? false),
            isProduction: (bool) ($resolved['is_production'] ?? false),
            merchantId: $resolved['merchant_id'] ?? null,
            clientKey: $resolved['client_key'] ?? null,
            hasServerKey: $serverKey !== '',
            enabledChannels: $resolved['enabled_channels'] ?? self::STANDARD_DIRECT_CHANNELS,
            paymentExpiryMinutes: (int) ($resolved['payment_expiry_minutes'] ?? PlatformPaymentSetting::DEFAULT_EXPIRY_MINUTES),
            snapJsUrl: (string) $resolved['snap_js_url'],
            snapBaseUrl: (string) $resolved['snap_base_url'],
            apiBaseUrl: (string) $resolved['core_api_base_url'],
            paymentDisplayMode: (string) ($resolved['payment_display_mode'] ?? 'both'),
            defaultPaymentMode: (string) ($resolved['default_payment_mode'] ?? 'snap'),
            enabledCoreChannels: $resolved['enabled_core_channels'] ?? [],
        );
    }

    /**
     * Return the decrypted Midtrans Platform Server Key strictly for server-side HTTP Authorization headers.
     */
    public function getServerKey(): ?string
    {
        $resolved = $this->settingService->resolveActiveConfig();
        $serverKey = trim((string) ($resolved['server_key'] ?? ''));

        return $serverKey !== '' ? $serverKey : null;
    }

    /**
     * Evaluate Platform Midtrans readiness and return specific Indonesian diagnostics for Backoffice and checkout guards.
     *
     * @return array{
     *     is_ready: bool,
     *     issues: list<string>,
     *     mode_label: string,
     *     enabled_channels_count: int
     * }
     */
    public function getReadinessDiagnostics(): array
    {
        $config = $this->getConfig();
        $serverKey = $this->getServerKey();
        $issues = [];

        if (! $config->isActive) {
            $issues[] = 'Status gateway Midtrans Platform belum diaktifkan.';
        }

        if ($config->clientKey === null || trim($config->clientKey) === '') {
            $issues[] = 'Client Key Midtrans Platform belum diisi.';
        }

        if ($serverKey === null) {
            $issues[] = 'Server Key Midtrans Platform belum diisi.';
        }

        if ($config->enabledChannels === []) {
            $issues[] = 'Minimal 1 metode pembayaran harus diaktifkan.';
        }

        if (! $config->isProduction) {
            if ($config->clientKey !== null && ! str_starts_with($config->clientKey, 'SB-Mid-')) {
                $issues[] = 'Mode Sandbox aktif tetapi Client Key bukan prefix SB-Mid-.';
            }

            if ($serverKey !== null && ! str_starts_with($serverKey, 'SB-Mid-')) {
                $issues[] = 'Mode Sandbox aktif tetapi Server Key bukan prefix SB-Mid-.';
            }
        } else {
            if ($config->clientKey !== null && str_starts_with($config->clientKey, 'SB-Mid-')) {
                $issues[] = 'Mode Production aktif tetapi Client Key masih menggunakan prefix Sandbox (SB-Mid-).';
            }

            if ($serverKey !== null && str_starts_with($serverKey, 'SB-Mid-')) {
                $issues[] = 'Mode Production aktif tetapi Server Key masih menggunakan prefix Sandbox (SB-Mid-).';
            }
        }

        return [
            'is_ready' => $issues === [],
            'issues' => $issues,
            'mode_label' => $config->isProduction ? 'Production' : 'Sandbox',
            'enabled_channels_count' => count($config->enabledChannels),
        ];
    }

    /**
     * Determine whether a Direct-to-Channel payment slug (including aliases like mandiri_va/echannel) is currently enabled.
     */
    public function isChannelEnabled(string $channelSlug): bool
    {
        $normalized = $this->normalizeChannelSlug($channelSlug);

        if ($normalized === '') {
            return false;
        }

        return in_array($normalized, $this->getConfig()->enabledChannels, true);
    }

    /**
     * Normalize channel slug aliases into canonical Platform enabled_channels identifiers.
     */
    public function normalizeChannelSlug(string $channelSlug): string
    {
        $normalized = strtolower(trim($channelSlug));

        return match ($normalized) {
            'mandiri_va' => 'echannel',
            'other_qris' => 'qris',
            default => $normalized,
        };
    }

    /**
     * Persist updated Platform payment settings via PlatformPaymentSettingService and invalidate cache cleanly.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateSettings(array $data, ?int $userId = null): PlatformPaymentSetting
    {
        return $this->settingService->updateSettings($data, $userId);
    }

    /**
     * Probe Midtrans Platform API authentication safely via GET /v2/PING-CHECK-CONNECTION/status.
     *
     * @return array{
     *     connected: bool,
     *     status_code: int|null,
     *     environment: string,
     *     message: string
     * }
     */
    public function testConnection(?string $overrideServerKey = null, ?bool $overrideIsProduction = null): array
    {
        $overrideEnv = $overrideIsProduction !== null
            ? ($overrideIsProduction ? MidtransEnvironment::Production : MidtransEnvironment::Sandbox)
            : null;

        return $this->settingService->testConnection(
            overrideServerKey: $overrideServerKey,
            overrideEnv: $overrideEnv,
        );
    }

    /**
     * Return human-readable Indonesian labels for all Direct-to-Channel Midtrans Platform checkout options.
     *
     * @return array<string, string>
     */
    public function directChannelOptions(): array
    {
        return [
            'qris' => 'QRIS (GoPay, OVO, DANA, ShopeePay, Mobile Banking)',
            'bca_va' => 'Virtual Account — BCA VA',
            'bni_va' => 'Virtual Account — BNI VA',
            'bri_va' => 'Virtual Account — BRI VA',
            'echannel' => 'Virtual Account — Mandiri Bill (echannel)',
            'permata_va' => 'Virtual Account — Permata VA',
            'gopay' => 'E-Wallet — GoPay',
            'shopeepay' => 'E-Wallet — ShopeePay',
        ];
    }
}
