<?php

declare(strict_types=1);

namespace Modules\Platform\Data;

/**
 * Immutable DTO representing sanitized Platform Midtrans configuration (never contains plaintext server_key).
 */
readonly class PlatformPaymentConfigData
{
    /**
     * Construct a sanitized Platform Midtrans configuration snapshot for SaaS subscription billing (SUB-...).
     *
     * @param  list<string>  $enabledChannels
     * @param  list<string>  $enabledCoreChannels
     */
    public function __construct(
        public bool $isActive,
        public bool $isProduction,
        public ?string $merchantId,
        public ?string $clientKey,
        public bool $hasServerKey,
        public array $enabledChannels,
        public int $paymentExpiryMinutes,
        public string $snapJsUrl,
        public string $snapBaseUrl,
        public string $apiBaseUrl,
        public string $paymentDisplayMode,
        public string $defaultPaymentMode,
        public array $enabledCoreChannels,
    ) {}

    /**
     * Convert this sanitized configuration DTO into a plain array safe for non-secret inspection.
     *
     * @return array{
     *     is_active: bool,
     *     is_production: bool,
     *     merchant_id: string|null,
     *     client_key: string|null,
     *     has_server_key: bool,
     *     enabled_channels: list<string>,
     *     payment_expiry_minutes: int,
     *     snap_js_url: string,
     *     snap_base_url: string,
     *     api_base_url: string,
     *     payment_display_mode: string,
     *     default_payment_mode: string,
     *     enabled_core_channels: list<string>
     * }
     */
    public function toArray(): array
    {
        return [
            'is_active' => $this->isActive,
            'is_production' => $this->isProduction,
            'merchant_id' => $this->merchantId,
            'client_key' => $this->clientKey,
            'has_server_key' => $this->hasServerKey,
            'enabled_channels' => $this->enabledChannels,
            'payment_expiry_minutes' => $this->paymentExpiryMinutes,
            'snap_js_url' => $this->snapJsUrl,
            'snap_base_url' => $this->snapBaseUrl,
            'api_base_url' => $this->apiBaseUrl,
            'payment_display_mode' => $this->paymentDisplayMode,
            'default_payment_mode' => $this->defaultPaymentMode,
            'enabled_core_channels' => $this->enabledCoreChannels,
        ];
    }
}
