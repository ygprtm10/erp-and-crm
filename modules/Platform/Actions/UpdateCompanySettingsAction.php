<?php

declare(strict_types=1);

namespace Modules\Platform\Actions;

use App\Models\Company;
use InvalidArgumentException;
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
            'fonnte_token' => $fonnteToken !== '' ? $fonnteToken : null,
            'payment_gateway_mode' => $mode,
            'midtrans_is_production' => (bool) ($attributes['midtrans_is_production'] ?? false),
            'midtrans_merchant_id' => $merchantId !== '' ? $merchantId : null,
            'midtrans_server_key' => $serverKey !== '' ? $serverKey : null,
            'midtrans_client_key' => $clientKey !== '' ? $clientKey : null,
            'midtrans_enabled_core_channels' => $this->normalizeChannels($attributes['midtrans_enabled_core_channels'] ?? null),
            'midtrans_expiry_minutes' => $this->normalizeExpiryMinutes($attributes['midtrans_expiry_minutes'] ?? null),
        ];

        /** Persist optional HRIS payroll defaults only when provided to preserve existing flags. */
        if (array_key_exists('enable_pph21', $attributes)) {
            $payload['enable_pph21'] = (bool) $attributes['enable_pph21'];
        }

        if (array_key_exists('enable_bpjs_kesehatan', $attributes)) {
            $payload['enable_bpjs_kesehatan'] = (bool) $attributes['enable_bpjs_kesehatan'];
        }

        if (array_key_exists('enable_bpjs_ketenagakerjaan', $attributes)) {
            $payload['enable_bpjs_ketenagakerjaan'] = (bool) $attributes['enable_bpjs_ketenagakerjaan'];
        }

        if (array_key_exists('bpjs_jkk_rate', $attributes)) {
            $payload['bpjs_jkk_rate'] = bcadd((string) $attributes['bpjs_jkk_rate'], '0', 4);
        }

        /** Persist optional Membership auto-billing defaults only when provided. */
        if (array_key_exists('membership_auto_billing_enabled', $attributes)) {
            $payload['membership_auto_billing_enabled'] = (bool) $attributes['membership_auto_billing_enabled'];
        }

        if (array_key_exists('membership_renewal_days_before', $attributes)) {
            $payload['membership_renewal_days_before'] = $this->normalizeMembershipRenewalDaysBefore(
                $attributes['membership_renewal_days_before']
            );
        }

        if (array_key_exists('membership_auto_billing_time', $attributes)) {
            $payload['membership_auto_billing_time'] = $this->normalizeMembershipAutoBillingTime(
                $attributes['membership_auto_billing_time']
            );
        }

        if (array_key_exists('membership_auto_billing_send_whatsapp', $attributes)) {
            $payload['membership_auto_billing_send_whatsapp'] = (bool) $attributes['membership_auto_billing_send_whatsapp'];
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
     * Validate and normalize membership auto-billing lead days within 1..30.
     */
    private function normalizeMembershipRenewalDaysBefore(mixed $raw): int
    {
        if ($raw === null || $raw === '') {
            return CompanySetting::DEFAULT_MEMBERSHIP_RENEWAL_DAYS_BEFORE;
        }

        $days = filter_var($raw, FILTER_VALIDATE_INT);

        if ($days === false || $days < 1 || $days > 30) {
            throw new InvalidArgumentException('Membership renewal days before must be an integer between 1 and 30.');
        }

        return $days;
    }

    /**
     * Validate and normalize daily membership auto-billing execution time to HH:MM format.
     */
    private function normalizeMembershipAutoBillingTime(mixed $raw): string
    {
        if ($raw === null || trim((string) $raw) === '') {
            return CompanySetting::DEFAULT_MEMBERSHIP_AUTO_BILLING_TIME;
        }

        $trimmed = trim((string) $raw);

        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $trimmed, $matches) !== 1) {
            throw new InvalidArgumentException('Membership auto-billing time must be in valid 24-hour HH:MM format.');
        }

        return $matches[1].':'.$matches[2];
    }
}
