<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransDisplayMode;
use Modules\Platform\Enums\MidtransEnvironment;
use Modules\Platform\Enums\MidtransPaymentMode;

/**
 * Global singleton settings for Platform-owned Midtrans credentials used exclusively for SaaS subscription billing.
 *
 * @property int $id
 * @property bool $is_enabled
 * @property bool $is_active
 * @property MidtransEnvironment $environment
 * @property bool $is_production
 * @property string|null $merchant_id
 * @property string|null $client_key
 * @property string|null $server_key
 * @property MidtransDisplayMode $payment_display_mode
 * @property MidtransPaymentMode $default_payment_mode
 * @property array<int, string>|null $enabled_core_channels
 * @property array<int, string>|null $enabled_channels
 * @property int $payment_expiry_minutes
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PlatformPaymentSetting extends Model
{
    /**
     * Cache key used to store the resolved singleton Platform payment settings record (array-backed for Laravel 13 safety).
     */
    public const CACHE_KEY = 'platform.payment_settings.singleton.v2';

    /**
     * Legacy cache key cleared on save/delete to evict any stale pre-v2 cached objects.
     */
    public const LEGACY_CACHE_KEY = 'platform.payment_settings.singleton';

    /**
     * Default Direct-to-Channel Midtrans Platform payment channels for SUB-... subscriptions.
     *
     * @var list<string>
     */
    public const DEFAULT_ENABLED_CHANNELS = [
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
     * Default Midtrans Snap transaction expiry duration in minutes.
     */
    public const DEFAULT_EXPIRY_MINUTES = 15;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'platform_payment_settings';

    /**
     * Default attribute values applied to unsaved or newly initialized singleton instances.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_enabled' => false,
        'is_active' => false,
        'environment' => 'sandbox',
        'is_production' => false,
        'payment_display_mode' => 'both',
        'default_payment_mode' => 'snap',
        'payment_expiry_minutes' => 15,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'is_enabled',
        'is_active',
        'environment',
        'is_production',
        'merchant_id',
        'client_key',
        'server_key',
        'payment_display_mode',
        'default_payment_mode',
        'enabled_core_channels',
        'enabled_channels',
        'payment_expiry_minutes',
        'updated_by',
    ];

    /**
     * Prevent encrypted API credentials from leaking during model serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'server_key',
        'client_key',
    ];

    /**
     * Automatically invalidate cached settings whenever the singleton record is saved or deleted.
     */
    protected static function booted(): void
    {
        static::saved(static function (): void {
            Cache::forget(self::CACHE_KEY);
            Cache::forget(self::LEGACY_CACHE_KEY);
        });

        static::deleted(static function (): void {
            Cache::forget(self::CACHE_KEY);
            Cache::forget(self::LEGACY_CACHE_KEY);
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'is_active' => 'boolean',
            'environment' => MidtransEnvironment::class,
            'is_production' => 'boolean',
            'client_key' => 'encrypted',
            'server_key' => 'encrypted',
            'payment_display_mode' => MidtransDisplayMode::class,
            'default_payment_mode' => MidtransPaymentMode::class,
            'enabled_core_channels' => 'array',
            'enabled_channels' => 'array',
            'payment_expiry_minutes' => 'integer',
        ];
    }

    /**
     * Return effective enabled Direct-to-Channel slugs for SUB-... checkout, defaulting to all standard channels when null.
     *
     * @return list<string>
     */
    public function resolvedEnabledChannels(): array
    {
        $channels = $this->enabled_channels;

        if (! is_array($channels)) {
            return self::DEFAULT_ENABLED_CHANNELS;
        }

        $allowed = self::DEFAULT_ENABLED_CHANNELS;
        $normalized = [];

        foreach ($channels as $value) {
            $slug = strtolower(trim((string) $value));

            if ($slug === 'mandiri_va') {
                $slug = 'echannel';
            } elseif ($slug === 'other_qris') {
                $slug = 'qris';
            }

            if (in_array($slug, $allowed, true)) {
                $normalized[] = $slug;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Return the configured Midtrans Snap expiry duration clamped safely between 5 and 1440 minutes.
     */
    public function resolvedPaymentExpiryMinutes(): int
    {
        $minutes = (int) ($this->payment_expiry_minutes ?? self::DEFAULT_EXPIRY_MINUTES);

        if ($minutes < 5 || $minutes > 1440) {
            return self::DEFAULT_EXPIRY_MINUTES;
        }

        return $minutes;
    }

    /**
     * Return effective enabled Core API channel slugs, falling back to all supported channels when null.
     *
     * @return list<string>
     */
    public function resolvedEnabledCoreChannels(): array
    {
        $channels = $this->enabled_core_channels;

        if (! is_array($channels)) {
            return MidtransCoreChannel::values();
        }

        $allowed = MidtransCoreChannel::values();

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $value): string => (string) $value, $channels),
            static fn (string $value): bool => in_array($value, $allowed, true),
        )));
    }

    /**
     * Define the Super Admin user who last updated the Platform payment settings.
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
