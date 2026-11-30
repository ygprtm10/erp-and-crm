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
 * @property MidtransEnvironment $environment
 * @property string|null $merchant_id
 * @property string|null $client_key
 * @property string|null $server_key
 * @property MidtransDisplayMode $payment_display_mode
 * @property MidtransPaymentMode $default_payment_mode
 * @property array<int, string>|null $enabled_core_channels
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PlatformPaymentSetting extends Model
{
    /**
     * Cache key used to store the resolved singleton Platform payment settings record.
     */
    public const CACHE_KEY = 'platform.payment_settings.singleton';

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
        'environment' => 'sandbox',
        'payment_display_mode' => 'both',
        'default_payment_mode' => 'snap',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'is_enabled',
        'environment',
        'merchant_id',
        'client_key',
        'server_key',
        'payment_display_mode',
        'default_payment_mode',
        'enabled_core_channels',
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
        });

        static::deleted(static function (): void {
            Cache::forget(self::CACHE_KEY);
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
            'environment' => MidtransEnvironment::class,
            'client_key' => 'encrypted',
            'server_key' => 'encrypted',
            'payment_display_mode' => MidtransDisplayMode::class,
            'default_payment_mode' => MidtransPaymentMode::class,
            'enabled_core_channels' => 'array',
        ];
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
