<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\PaymentGatewayMode;

/**
 * Stores per-column tenant configuration including encrypted BYOG payment and messaging credentials.
 *
 * @property int $id
 * @property int $company_id
 * @property string $currency
 * @property string $tax_rate
 * @property string $timezone
 * @property string|null $logo_path
 * @property PaymentGatewayMode $payment_gateway_mode
 * @property bool $midtrans_is_production
 * @property string|null $midtrans_merchant_id
 * @property string|null $midtrans_server_key
 * @property string|null $midtrans_client_key
 * @property array<int, string>|null $midtrans_enabled_core_channels
 * @property string|null $fonnte_token
 * @property string $invoice_prefix
 * @property bool $enable_pph21
 * @property bool $enable_bpjs_kesehatan
 * @property bool $enable_bpjs_ketenagakerjaan
 * @property string $bpjs_jkk_rate
 * @property bool $membership_auto_billing_enabled
 * @property int $membership_renewal_days_before
 * @property string $membership_auto_billing_time
 * @property bool $membership_auto_billing_send_whatsapp
 * @property Carbon|null $membership_auto_billing_last_run_at
 */
class CompanySetting extends Model
{
    use BelongsToCompany;

    /**
     * Default Direct-to-Channel Snap channels enabled for a tenant before explicit customization.
     *
     * @var list<string>
     */
    public const DEFAULT_TENANT_CHANNELS = [
        'qris',
        'mandiri_va',
        'bca_va',
        'bni_va',
        'bri_va',
        'permata_va',
    ];

    /**
     * Default Midtrans Snap payment expiry duration in minutes for tenant BYOG checkouts.
     */
    public const DEFAULT_MIDTRANS_EXPIRY_MINUTES = 15;

    /**
     * Default number of days prior to membership expiry when automatic renewal invoices are issued.
     */
    public const DEFAULT_MEMBERSHIP_RENEWAL_DAYS_BEFORE = 7;

    /**
     * Default daily execution time (HH:MM in tenant timezone) for membership auto-billing.
     */
    public const DEFAULT_MEMBERSHIP_AUTO_BILLING_TIME = '07:00';

    /**
     * Default attribute values applied to unsaved CompanySetting instances.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'currency' => 'IDR',
        'tax_rate' => '0.00',
        'timezone' => 'Asia/Jakarta',
        'payment_gateway_mode' => 'manual_only',
        'midtrans_is_production' => false,
        'midtrans_expiry_minutes' => 15,
        'invoice_prefix' => 'INV-',
        'enable_pph21' => false,
        'enable_bpjs_kesehatan' => false,
        'enable_bpjs_ketenagakerjaan' => false,
        'bpjs_jkk_rate' => '0.0024',
        'membership_auto_billing_enabled' => true,
        'membership_renewal_days_before' => 7,
        'membership_auto_billing_time' => '07:00',
        'membership_auto_billing_send_whatsapp' => true,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'currency',
        'tax_rate',
        'timezone',
        'logo_path',
        'payment_gateway_mode',
        'midtrans_is_production',
        'midtrans_merchant_id',
        'midtrans_server_key',
        'midtrans_client_key',
        'midtrans_enabled_core_channels',
        'midtrans_expiry_minutes',
        'fonnte_token',
        'invoice_prefix',
        'enable_pph21',
        'enable_bpjs_kesehatan',
        'enable_bpjs_ketenagakerjaan',
        'bpjs_jkk_rate',
        'membership_auto_billing_enabled',
        'membership_renewal_days_before',
        'membership_auto_billing_time',
        'membership_auto_billing_send_whatsapp',
        'membership_auto_billing_last_run_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tax_rate' => 'decimal:2',
            'payment_gateway_mode' => PaymentGatewayMode::class,
            'midtrans_is_production' => 'boolean',
            'midtrans_server_key' => 'encrypted',
            'midtrans_enabled_core_channels' => 'array',
            'midtrans_expiry_minutes' => 'integer',
            'fonnte_token' => 'encrypted',
            'enable_pph21' => 'boolean',
            'enable_bpjs_kesehatan' => 'boolean',
            'enable_bpjs_ketenagakerjaan' => 'boolean',
            'bpjs_jkk_rate' => 'decimal:4',
            'membership_auto_billing_enabled' => 'boolean',
            'membership_renewal_days_before' => 'integer',
            'membership_auto_billing_send_whatsapp' => 'boolean',
            'membership_auto_billing_last_run_at' => 'datetime',
        ];
    }

    /**
     * Return effective membership renewal lead days clamped between 1 and 30.
     */
    public function resolvedMembershipRenewalDaysBefore(): int
    {
        $days = (int) ($this->membership_renewal_days_before ?? self::DEFAULT_MEMBERSHIP_RENEWAL_DAYS_BEFORE);

        if ($days < 1 || $days > 30) {
            return self::DEFAULT_MEMBERSHIP_RENEWAL_DAYS_BEFORE;
        }

        return $days;
    }

    /**
     * Return the effective tenant timezone identifier with Asia/Jakarta fallback.
     */
    public function resolvedTimezone(): string
    {
        $timezone = trim((string) ($this->timezone ?? ''));

        return $timezone !== '' ? $timezone : 'Asia/Jakarta';
    }

    /**
     * Return effective daily membership auto-billing time normalized to 24-hour HH:MM format.
     */
    public function resolvedMembershipAutoBillingTime(): string
    {
        $raw = trim((string) ($this->membership_auto_billing_time ?? ''));

        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $raw, $matches) === 1) {
            return $matches[1].':'.$matches[2];
        }

        return self::DEFAULT_MEMBERSHIP_AUTO_BILLING_TIME;
    }

    /**
     * Return effective Midtrans Snap payment expiry minutes clamped between 5 and 1440.
     */
    public function resolvedMidtransExpiryMinutes(): int
    {
        $minutes = (int) ($this->midtrans_expiry_minutes ?? self::DEFAULT_MIDTRANS_EXPIRY_MINUTES);

        if ($minutes < 5 || $minutes > 1440) {
            return self::DEFAULT_MIDTRANS_EXPIRY_MINUTES;
        }

        return $minutes;
    }

    /**
     * Return effective enabled BYOG Midtrans channel slugs, falling back to default Indonesian channels when unset.
     *
     * @return list<string>
     */
    public function resolvedEnabledCoreChannels(): array
    {
        $channels = $this->midtrans_enabled_core_channels;

        if (! is_array($channels)) {
            return self::DEFAULT_TENANT_CHANNELS;
        }

        $allowed = MidtransCoreChannel::values();

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $value): string => (string) $value, $channels),
            static fn (string $value): bool => in_array($value, $allowed, true),
        )));
    }
}
