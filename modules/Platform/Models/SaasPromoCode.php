<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Platform\Enums\PromoApplicableTarget;
use Modules\Platform\Enums\PromoDiscountType;
use Modules\Platform\Support\LandingCmsCache;

/**
 * Defines a SaaS subscription promo code (voucher) managed in /backoffice with strict usage limits and bcmath discounts.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $description_id
 * @property string|null $description_en
 * @property PromoDiscountType $discount_type
 * @property string $discount_value
 * @property string|null $max_discount_amount
 * @property string $min_transaction_amount
 * @property PromoApplicableTarget $applicable_target
 * @property array<int, int>|null $applicable_bundle_ids
 * @property array<int, string>|null $applicable_cycles
 * @property int|null $max_total_uses
 * @property int $used_count
 * @property int $max_uses_per_company
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property bool $is_active
 * @property bool $show_banner_on_pricing
 */
class SaasPromoCode extends Model
{
    /**
     * Default attribute values for newly instantiated promo codes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'discount_type' => 'percentage',
        'discount_value' => '0.0000',
        'min_transaction_amount' => '0.0000',
        'applicable_target' => 'all',
        'used_count' => 0,
        'max_uses_per_company' => 1,
        'is_active' => true,
        'show_banner_on_pricing' => false,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'description_id',
        'description_en',
        'discount_type',
        'discount_value',
        'max_discount_amount',
        'min_transaction_amount',
        'applicable_target',
        'applicable_bundle_ids',
        'applicable_cycles',
        'max_total_uses',
        'used_count',
        'max_uses_per_company',
        'starts_at',
        'ends_at',
        'is_active',
        'show_banner_on_pricing',
    ];

    /**
     * Normalize promo codes to uppercase on save and invalidate public catalog caches.
     */
    protected static function booted(): void
    {
        static::saving(static function (self $promo): void {
            $promo->code = strtoupper(trim((string) $promo->code));
        });

        static::saved(static function (): void {
            LandingCmsCache::flush();
        });

        static::deleted(static function (): void {
            LandingCmsCache::flush();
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
            'discount_type' => PromoDiscountType::class,
            'discount_value' => 'decimal:4',
            'max_discount_amount' => 'decimal:4',
            'min_transaction_amount' => 'decimal:4',
            'applicable_target' => PromoApplicableTarget::class,
            'applicable_bundle_ids' => 'array',
            'applicable_cycles' => 'array',
            'max_total_uses' => 'integer',
            'used_count' => 'integer',
            'max_uses_per_company' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
            'show_banner_on_pricing' => 'boolean',
        ];
    }

    /**
     * Define all redemption audit entries linked to this promo code.
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(SaasPromoCodeRedemption::class, 'promo_code_id');
    }
}
