<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Platform\Support\LandingCmsCache;

/**
 * Defines an industry bundle containing a curated set of SaaS modules, bilingual copy, promo pricing, and centralized feature highlights.
 *
 * @property int $id
 * @property string $slug
 * @property string $name
 * @property string|null $name_en
 * @property string|null $description_id
 * @property string|null $description_en
 * @property string $monthly_price
 * @property string $annual_price
 * @property string $yearly_price
 * @property string|null $promo_monthly_price
 * @property string|null $promo_yearly_price
 * @property string|null $promo_badge_id
 * @property string|null $promo_badge_en
 * @property Carbon|null $promo_starts_at
 * @property Carbon|null $promo_ends_at
 * @property bool $is_popular
 * @property string|null $badge_label_id
 * @property string|null $badge_label_en
 * @property array<int, array{label_id?: string, label_en?: string, included?: bool}>|null $feature_highlights
 * @property int $sort_order
 * @property array<int, int>|null $module_ids
 * @property bool $is_active
 * @property bool $show_on_landing
 */
class SaasBundle extends Model
{
    /**
     * Default attribute values for newly instantiated bundles.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'monthly_price' => '0.0000',
        'annual_price' => '0.0000',
        'yearly_price' => '0.0000',
        'is_popular' => false,
        'sort_order' => 0,
        'is_active' => true,
        'show_on_landing' => true,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'name',
        'name_en',
        'description_id',
        'description_en',
        'monthly_price',
        'annual_price',
        'yearly_price',
        'promo_monthly_price',
        'promo_yearly_price',
        'promo_badge_id',
        'promo_badge_en',
        'promo_starts_at',
        'promo_ends_at',
        'is_popular',
        'badge_label_id',
        'badge_label_en',
        'feature_highlights',
        'sort_order',
        'module_ids',
        'is_active',
        'show_on_landing',
    ];

    /**
     * Synchronize annual_price and yearly_price automatically and flush catalog caches on save or delete.
     */
    protected static function booted(): void
    {
        static::saving(static function (self $bundle): void {
            /** Keep legacy annual_price and new yearly_price strictly synchronized. */
            if ($bundle->isDirty('yearly_price') && ! $bundle->isDirty('annual_price')) {
                $bundle->annual_price = $bundle->yearly_price ?? '0.0000';
            } elseif ($bundle->isDirty('annual_price') && ! $bundle->isDirty('yearly_price')) {
                $bundle->yearly_price = $bundle->annual_price ?? '0.0000';
            } elseif ($bundle->yearly_price === null && $bundle->annual_price !== null) {
                $bundle->yearly_price = $bundle->annual_price;
            } elseif ($bundle->annual_price === null && $bundle->yearly_price !== null) {
                $bundle->annual_price = $bundle->yearly_price;
            }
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
            'monthly_price' => 'decimal:4',
            'annual_price' => 'decimal:4',
            'yearly_price' => 'decimal:4',
            'promo_monthly_price' => 'decimal:4',
            'promo_yearly_price' => 'decimal:4',
            'promo_starts_at' => 'datetime',
            'promo_ends_at' => 'datetime',
            'is_popular' => 'boolean',
            'feature_highlights' => 'array',
            'sort_order' => 'integer',
            'module_ids' => 'array',
            'is_active' => 'boolean',
            'show_on_landing' => 'boolean',
        ];
    }
}
