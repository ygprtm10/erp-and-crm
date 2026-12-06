<?php

declare(strict_types=1);

namespace Modules\Platform\Actions;

use App\Models\Company;
use InvalidArgumentException;
use Modules\Core\Models\Tag;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\PaymentGatewayMode;
use Modules\Platform\Models\CompanySetting;

/**
 * Validates and persists per-column tenant settings including encrypted BYOG gateway credentials.
 */
class UpdateCompanySettingsAction
{
    /**
     * Update or create the settings record for the given tenant company.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function execute(Company $company, array $attributes): CompanySetting
    {
        $rawMode = $attributes['payment_gateway_mode'] ?? PaymentGatewayMode::ManualOnly;
        $mode = $rawMode instanceof PaymentGatewayMode
            ? $rawMode
            : PaymentGatewayMode::from((string) $rawMode);

        $serverKey = isset($attributes['midtrans_server_key']) ? trim((string) $attributes['midtrans_server_key']) : '';
        $clientKey = isset($attributes['midtrans_client_key']) ? trim((string) $attributes['midtrans_client_key']) : '';

        /** Enforce mandatory Midtrans keys whenever the tenant selects own_midtrans mode. */
        if ($mode === PaymentGatewayMode::OwnMidtrans && ($serverKey === '' || $clientKey === '')) {
            throw new InvalidArgumentException('Midtrans server key and client key are required for own_midtrans mode.');
        }

        $fonnteToken = isset($attributes['fonnte_token']) ? trim((string) $attributes['fonnte_token']) : '';
        $merchantId = isset($attributes['midtrans_merchant_id']) ? trim((string) $attributes['midtrans_merchant_id']) : '';

        $payload = [
            'currency' => strtoupper(trim((string) ($attributes['currency'] ?? 'IDR'))),
            'tax_rate' => bcadd((string) ($attributes['tax_rate'] ?? '0.00'), '0', 2),
            'timezone' => trim((string) ($attributes['timezone'] ?? 'Asia/Jakarta')),
            'invoice_prefix' => trim((string) ($attributes['invoice_prefix'] ?? 'INV-')),
            'default_pos_tag_id' => $this->normalizeDefaultPosTagId($company, $attributes['default_pos_tag_id'] ?? null),
            'fonnte_token' => $fonnteToken !== '' ? $fonnteToken : null,
            'payment_gateway_mode' => $mode,
            'midtrans_is_production' => (bool) ($attributes['midtrans_is_production'] ?? false),
            'midtrans_merchant_id' => $merchantId !== '' ? $merchantId : null,
            'midtrans_server_key' => $serverKey !== '' ? $serverKey : null,
            'midtrans_client_key' => $clientKey !== '' ? $clientKey : null,
            'midtrans_enabled_core_channels' => $this->normalizeChannels($attributes['midtrans_enabled_core_channels'] ?? null),
            'midtrans_expiry_minutes' => $this->normalizeExpiryMinutes($attributes['midtrans_expiry_minutes'] ?? null),
        ];

        if (array_key_exists('phone', $attributes)) {
            $phone = trim((string) ($attributes['phone'] ?? ''));
            $payload['phone'] = $phone !== '' ? $phone : null;
        }

        if (array_key_exists('address', $attributes)) {
            $address = trim((string) ($attributes['address'] ?? ''));
            $payload['address'] = $address !== '' ? $address : null;
        }

        return CompanySetting::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $company->getKey()],
                $payload,
            );
    }

    /**
     * Normalize optional tenant Core API channel list to valid MidtransCoreChannel enum values.
     *
     * @return list<string>|null
     */
    private function normalizeChannels(mixed $channels): ?array
    {
        if ($channels === null) {
            return null;
        }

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
     * Validate and normalize tenant Midtrans Snap expiry minutes within 5..1440.
     */
    private function normalizeExpiryMinutes(mixed $raw): int
    {
        if ($raw === null || $raw === '') {
            return CompanySetting::DEFAULT_MIDTRANS_EXPIRY_MINUTES;
        }

        $minutes = filter_var($raw, FILTER_VALIDATE_INT);

        if ($minutes === false || $minutes < 5 || $minutes > 1440) {
            throw new InvalidArgumentException('Midtrans expiry minutes must be an integer between 5 and 1440.');
        }

        return $minutes;
    }

    /**
     * Validate that an optional default_pos_tag_id exists and belongs strictly to the target company.
     */
    private function normalizeDefaultPosTagId(Company $company, mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $tagId = (int) $raw;
        if ($tagId <= 0) {
            return null;
        }

        $belongsToCompany = Tag::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->whereKey($tagId)
            ->exists();

        if (! $belongsToCompany) {
            throw new InvalidArgumentException('Default POS tag must belong to the target company.');
        }

        return $tagId;
    }
}
