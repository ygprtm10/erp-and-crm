<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransDisplayMode;
use Modules\Platform\Enums\MidtransEnvironment;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Models\PlatformPaymentSetting;
use Throwable;

/**
 * Manages global Platform Midtrans settings for SaaS subscription billing, encryption-safe updates, and connection probing.
 */
class PlatformPaymentSettingService
{
    /**
     * Retrieve the singleton Platform payment settings record using array-only caching (safe under Laravel 13 serializable_classes=false).
     */
    public function getSettings(): PlatformPaymentSetting
    {
        $cached = Cache::get(PlatformPaymentSetting::CACHE_KEY);

        if (! is_array($cached) || ! array_key_exists('exists', $cached)) {
            $record = PlatformPaymentSetting::query()->orderBy('id')->first();

            $cached = $record instanceof PlatformPaymentSetting
                ? ['exists' => true, 'attributes' => $record->getAttributes()]
                : ['exists' => false, 'attributes' => null];

            Cache::forever(PlatformPaymentSetting::CACHE_KEY, $cached);
        }

        if ($cached['exists'] === true && is_array($cached['attributes'] ?? null)) {
            /** @var PlatformPaymentSetting $hydrated */
            $hydrated = (new PlatformPaymentSetting)->newFromBuilder($cached['attributes']);

            return $hydrated;
        }

        return $this->makeDefaultSettings();
    }

    /**
     * Create or update the singleton Platform payment settings while preserving existing encrypted keys if left blank.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateSettings(array $data, ?int $userId = null): PlatformPaymentSetting
    {
        $updated = DB::transaction(function () use ($data, $userId): PlatformPaymentSetting {
            $record = PlatformPaymentSetting::query()
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if (! $record instanceof PlatformPaymentSetting) {
                $record = $this->makeDefaultSettings();
            }

            $payload = $this->prepareUpdatePayload($data, $record, $userId);
            $record->fill($payload);
            $record->save();

            return $record->refresh();
        });

        Cache::forget(PlatformPaymentSetting::CACHE_KEY);
        Cache::forget(PlatformPaymentSetting::LEGACY_CACHE_KEY);

        return $updated;
    }

    /**
     * Resolve effective Platform Midtrans configuration for SaaS billing, prioritizing database settings with config fallback.
     *
     * @return array{
     *     is_enabled: bool,
     *     is_active: bool,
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
     *     enabled_core_channels: list<string>,
     *     enabled_channels: list<string>,
     *     payment_expiry_minutes: int
     * }
     */
    public function resolveActiveConfig(): array
    {
        $settings = $this->getSettings();

        if ($settings->exists) {
            $environment = $settings->environment instanceof MidtransEnvironment
                ? $settings->environment
                : ($settings->is_production ? MidtransEnvironment::Production : MidtransEnvironment::Sandbox);
            $isProduction = (bool) ($settings->is_production || $environment->isProduction());
            $isActive = (bool) ($settings->is_active || $settings->is_enabled);
            $displayMode = $settings->payment_display_mode instanceof MidtransDisplayMode
                ? $settings->payment_display_mode
                : MidtransDisplayMode::Both;
            $defaultMode = $settings->default_payment_mode instanceof MidtransPaymentMode
                ? $settings->default_payment_mode
                : MidtransPaymentMode::Snap;

            return [
                'is_enabled' => $isActive,
                'is_active' => $isActive,
                'environment' => $isProduction ? MidtransEnvironment::Production->value : MidtransEnvironment::Sandbox->value,
                'is_production' => $isProduction,
                'merchant_id' => $this->nullableTrimmed($settings->merchant_id),
                'client_key' => $this->nullableTrimmed($settings->client_key),
                'server_key' => $this->nullableTrimmed($settings->server_key),
                'snap_base_url' => $this->resolveSnapBaseUrl($isProduction),
                'core_api_base_url' => $this->resolveCoreApiBaseUrl($isProduction),
                'snap_js_url' => $this->resolveSnapJsUrl($isProduction),
                'payment_display_mode' => $displayMode->value,
                'default_payment_mode' => $defaultMode->value,
                'enabled_core_channels' => $settings->resolvedEnabledCoreChannels(),
                'enabled_channels' => $settings->resolvedEnabledChannels(),
                'payment_expiry_minutes' => $settings->resolvedPaymentExpiryMinutes(),
            ];
        }

        /** Fallback to config/services.php when the database singleton has not been configured yet. */
        $isProduction = (bool) config('services.midtrans.is_production', false);
        $environment = $isProduction ? MidtransEnvironment::Production : MidtransEnvironment::Sandbox;
        $serverKey = $this->nullableTrimmed(config('services.midtrans.server_key'));
        $clientKey = $this->nullableTrimmed(config('services.midtrans.client_key'));
        $merchantId = $this->nullableTrimmed(config('services.midtrans.merchant_id'));
        $isActive = $serverKey !== null;

        return [
            'is_enabled' => $isActive,
            'is_active' => $isActive,
            'environment' => $environment->value,
            'is_production' => $isProduction,
            'merchant_id' => $merchantId,
            'client_key' => $clientKey,
            'server_key' => $serverKey,
            'snap_base_url' => $this->resolveSnapBaseUrl($isProduction),
            'core_api_base_url' => $this->resolveCoreApiBaseUrl($isProduction),
            'snap_js_url' => $this->resolveSnapJsUrl($isProduction),
            'payment_display_mode' => MidtransDisplayMode::Both->value,
            'default_payment_mode' => MidtransPaymentMode::Snap->value,
            'enabled_core_channels' => MidtransCoreChannel::values(),
            'enabled_channels' => PlatformPaymentSetting::DEFAULT_ENABLED_CHANNELS,
            'payment_expiry_minutes' => PlatformPaymentSetting::DEFAULT_EXPIRY_MINUTES,
        ];
    }

    /**
     * Test Midtrans Server Key validity safely via GET /v2/PING-CHECK-CONNECTION/status (404 = valid, 401 = invalid).
     *
     * @return array{
     *     connected: bool,
     *     status_code: int|null,
     *     environment: string,
     *     message: string
     * }
     */
    public function testConnection(?string $overrideServerKey = null, ?MidtransEnvironment $overrideEnv = null): array
    {
        $activeConfig = $this->resolveActiveConfig();
        $environment = $overrideEnv ?? MidtransEnvironment::from($activeConfig['environment']);
        $serverKey = $this->nullableTrimmed($overrideServerKey) ?? $activeConfig['server_key'];

        if ($serverKey === null) {
            return [
                'connected' => false,
                'status_code' => null,
                'environment' => $environment->value,
                'message' => 'Server Key Midtrans Platform belum diisi.',
            ];
        }

        $coreApiBaseUrl = $this->resolveCoreApiBaseUrl($environment->isProduction());

        try {
            $response = Http::withBasicAuth($serverKey, '')
                ->acceptJson()
                ->timeout(10)
                ->get("{$coreApiBaseUrl}/PING-CHECK-CONNECTION/status");

            $statusCode = $response->status();

            /** Midtrans responds with HTTP 404 when Basic Auth succeeds for a non-existent order ID. */
            if ($statusCode === 404 || $response->successful()) {
                return [
                    'connected' => true,
                    'status_code' => $statusCode,
                    'environment' => $environment->value,
                    'message' => 'Koneksi Midtrans berhasil diverifikasi (Server Key valid).',
                ];
            }

            if ($statusCode === 401) {
                return [
                    'connected' => false,
                    'status_code' => 401,
                    'environment' => $environment->value,
                    'message' => 'Server Key Midtrans tidak valid atau tidak sesuai environment.',
                ];
            }

            return [
                'connected' => false,
                'status_code' => $statusCode,
                'environment' => $environment->value,
                'message' => "Midtrans mengembalikan status HTTP {$statusCode}.",
            ];
        } catch (Throwable $exception) {
            return [
                'connected' => false,
                'status_code' => null,
                'environment' => $environment->value,
                'message' => 'Gagal menghubungi server Midtrans: '.$exception->getMessage(),
            ];
        }
    }

    /**
     * Resolve the Midtrans Snap API base URL for sandbox or production mode.
     */
    public function resolveSnapBaseUrl(bool $isProduction): string
    {
        $configured = $isProduction
            ? (string) config('services.midtrans.snap_production_url', 'https://app.midtrans.com/snap/v1')
            : (string) config('services.midtrans.snap_sandbox_url', 'https://app.sandbox.midtrans.com/snap/v1');

        return rtrim($configured, '/');
    }

    /**
     * Resolve the Midtrans Core API base URL for sandbox or production mode.
     */
    public function resolveCoreApiBaseUrl(bool $isProduction): string
    {
        $configured = $isProduction
            ? (string) config('services.midtrans.core_production_url', 'https://api.midtrans.com/v2')
            : (string) config('services.midtrans.core_sandbox_url', 'https://api.sandbox.midtrans.com/v2');

        return rtrim($configured, '/');
    }

    /**
     * Resolve the Midtrans Snap.js frontend script URL for sandbox or production mode.
     */
    public function resolveSnapJsUrl(bool $isProduction): string
    {
        return $isProduction
            ? 'https://app.midtrans.com/snap/snap.js'
            : 'https://app.sandbox.midtrans.com/snap/snap.js';
    }

    /**
     * Build a non-persisted PlatformPaymentSetting model populated with platform defaults.
     */
    private function makeDefaultSettings(): PlatformPaymentSetting
    {
        return new PlatformPaymentSetting([
            'is_enabled' => false,
            'is_active' => false,
            'environment' => MidtransEnvironment::Sandbox,
            'is_production' => false,
            'payment_display_mode' => MidtransDisplayMode::Both,
            'default_payment_mode' => MidtransPaymentMode::Snap,
            'enabled_core_channels' => MidtransCoreChannel::values(),
            'enabled_channels' => PlatformPaymentSetting::DEFAULT_ENABLED_CHANNELS,
            'payment_expiry_minutes' => PlatformPaymentSetting::DEFAULT_EXPIRY_MINUTES,
        ]);
    }

    /**
     * Sanitize update payload, keeping existing encrypted keys intact unless explicitly cleared or replaced.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function prepareUpdatePayload(array $data, PlatformPaymentSetting $existing, ?int $userId): array
    {
        $payload = [];

        if (array_key_exists('is_active', $data)) {
            $activeFlag = (bool) $data['is_active'];
            $payload['is_active'] = $activeFlag;
            $payload['is_enabled'] = $activeFlag;
        } elseif (array_key_exists('is_enabled', $data)) {
            $activeFlag = (bool) $data['is_enabled'];
            $payload['is_enabled'] = $activeFlag;
            $payload['is_active'] = $activeFlag;
        }

        if (array_key_exists('is_production', $data)) {
            $isProduction = (bool) $data['is_production'];
            $payload['is_production'] = $isProduction;
            $payload['environment'] = $isProduction ? MidtransEnvironment::Production : MidtransEnvironment::Sandbox;
        } elseif (array_key_exists('environment', $data)) {
            $env = $data['environment'] instanceof MidtransEnvironment
                ? $data['environment']
                : MidtransEnvironment::from((string) $data['environment']);
            $payload['environment'] = $env;
            $payload['is_production'] = $env->isProduction();
        }

        if (array_key_exists('merchant_id', $data)) {
            $payload['merchant_id'] = $this->nullableTrimmed($data['merchant_id']);
        }

        $this->applySecretField($data, $payload, 'client_key', 'clear_client_key');
        $this->applySecretField($data, $payload, 'server_key', 'clear_server_key');

        if (array_key_exists('payment_display_mode', $data)) {
            $payload['payment_display_mode'] = $data['payment_display_mode'] instanceof MidtransDisplayMode
                ? $data['payment_display_mode']
                : MidtransDisplayMode::from((string) $data['payment_display_mode']);
        }

        if (array_key_exists('default_payment_mode', $data)) {
            $payload['default_payment_mode'] = $data['default_payment_mode'] instanceof MidtransPaymentMode
                ? $data['default_payment_mode']
                : MidtransPaymentMode::from((string) $data['default_payment_mode']);
        }

        if (array_key_exists('enabled_core_channels', $data)) {
            $payload['enabled_core_channels'] = $this->normalizeChannels($data['enabled_core_channels']);
        } elseif (! $existing->exists && $existing->enabled_core_channels === null) {
            $payload['enabled_core_channels'] = MidtransCoreChannel::values();
        }

        if (array_key_exists('enabled_channels', $data)) {
            $payload['enabled_channels'] = $this->normalizeDirectChannels($data['enabled_channels']);
        } elseif (! $existing->exists && $existing->enabled_channels === null) {
            $payload['enabled_channels'] = PlatformPaymentSetting::DEFAULT_ENABLED_CHANNELS;
        }

        if (array_key_exists('payment_expiry_minutes', $data)) {
            $expiryMinutes = (int) $data['payment_expiry_minutes'];

            if ($expiryMinutes < 5 || $expiryMinutes > 1440) {
                throw new InvalidArgumentException('Durasi kedaluwarsa pembayaran harus antara 5 hingga 1440 menit.');
            }

            $payload['payment_expiry_minutes'] = $expiryMinutes;
        } elseif (! $existing->exists && $existing->payment_expiry_minutes === null) {
            $payload['payment_expiry_minutes'] = PlatformPaymentSetting::DEFAULT_EXPIRY_MINUTES;
        }

        if ($userId !== null) {
            $payload['updated_by'] = $userId;
        }

        return $payload;
    }

    /**
     * Preserve an existing encrypted credential when blank unless an explicit clear flag is passed.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $payload
     */
    private function applySecretField(array $data, array &$payload, string $field, string $clearFlag): void
    {
        $clearRequested = (bool) ($data[$clearFlag] ?? false);

        if ($clearRequested) {
            $payload[$field] = null;

            return;
        }

        if (! array_key_exists($field, $data)) {
            return;
        }

        $trimmed = $this->nullableTrimmed($data[$field]);

        if ($trimmed !== null) {
            $payload[$field] = $trimmed;
        }
    }

    /**
     * Filter enabled Core API channel selections to supported MidtransCoreChannel enum values.
     *
     * @return list<string>
     */
    private function normalizeChannels(mixed $channels): array
    {
        if (! is_array($channels)) {
            return [];
        }

        $allowed = MidtransCoreChannel::values();
        $normalized = [];

        foreach ($channels as $channel) {
            $value = $channel instanceof MidtransCoreChannel ? $channel->value : trim((string) $channel);

            if (! in_array($value, $allowed, true)) {
                throw new InvalidArgumentException("Unsupported Midtrans Core API channel [{$value}].");
            }

            $normalized[] = $value;
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Filter enabled Direct-to-Channel payment selections to canonical Platform channel slugs.
     *
     * @return list<string>
     */
    private function normalizeDirectChannels(mixed $channels): array
    {
        if (! is_array($channels)) {
            return [];
        }

        $allowed = PlatformPaymentSetting::DEFAULT_ENABLED_CHANNELS;
        $normalized = [];

        foreach ($channels as $channel) {
            $value = strtolower(trim((string) ($channel instanceof MidtransCoreChannel ? $channel->value : $channel)));

            if ($value === 'mandiri_va') {
                $value = 'echannel';
            } elseif ($value === 'other_qris') {
                $value = 'qris';
            }

            if (! in_array($value, $allowed, true)) {
                throw new InvalidArgumentException("Unsupported Midtrans Direct-to-Channel option [{$value}].");
            }

            $normalized[] = $value;
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Trim string values and convert empty strings to null.
     */
    private function nullableTrimmed(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
