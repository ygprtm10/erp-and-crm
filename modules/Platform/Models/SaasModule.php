<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Platform\Support\LandingCmsCache;

/**
 * Defines a sellable SaaS module in the global catalog with bilingual copy, add-on pricing, and optional promo pricing.
 *
 * @property int $id
 * @property string $slug
 * @property string $name
 * @property string|null $name_en
 * @property string|null $description_id
 * @property string|null $description_en
 * @property string $monthly_price
 * @property string|null $yearly_price
 * @property string|null $promo_monthly_price
 * @property string|null $promo_yearly_price
 * @property Carbon|null $promo_starts_at
 * @property Carbon|null $promo_ends_at
 * @property array<int, string>|null $required_modules
 * @property int $sort_order
 * @property bool $is_active
 * @property bool $show_on_landing
 */
class SaasModule extends Model
{
    /**
     * Default attribute values for newly instantiated modules.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'monthly_price' => '0.0000',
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
        'yearly_price',
        'promo_monthly_price',
        'promo_yearly_price',
        'promo_starts_at',
        'promo_ends_at',
        'required_modules',
        'sort_order',
        'is_active',
        'show_on_landing',
    ];

    /**
     * Automatically invalidate cached catalog datasets whenever a module is modified.
     */
    protected static function booted(): void
    {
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
            'yearly_price' => 'decimal:4',
            'promo_monthly_price' => 'decimal:4',
            'promo_yearly_price' => 'decimal:4',
            'promo_starts_at' => 'datetime',
            'promo_ends_at' => 'datetime',
            'required_modules' => 'array',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'show_on_landing' => 'boolean',
        ];
    }
}
