<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Tag;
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
 * @property string|null $phone
 * @property string|null $address
 * @property string|null $logo_path
 * @property PaymentGatewayMode $payment_gateway_mode
 * @property bool $midtrans_is_production
 * @property string|null $midtrans_merchant_id
 * @property string|null $midtrans_server_key
 * @property string|null $midtrans_client_key
 * @property array<int, string>|null $midtrans_enabled_core_channels
 * @property int $midtrans_expiry_minutes
 * @property string|null $fonnte_token
 * @property string $invoice_prefix
 * @property int|null $default_pos_tag_id
 * @property Carbon|null $onboarding_dismissed_at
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
        'phone',
        'address',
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
        'default_pos_tag_id',
        'onboarding_dismissed_at',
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
            'default_pos_tag_id' => 'integer',
            'onboarding_dismissed_at' => 'datetime',
        ];
    }

    /**
     * Define the optional default Tag / Division pre-selected on the POS Cashier page.
     */
    public function defaultPosTag(): BelongsTo
    {
        return $this->belongsTo(Tag::class, 'default_pos_tag_id');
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
