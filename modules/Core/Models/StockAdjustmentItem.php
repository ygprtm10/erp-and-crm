<?php

declare(strict_types=1);

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Line item inside a StockAdjustment capturing system quantity, physical count, delta, and valuation impact.
 *
 * @property int $id
 * @property int $stock_adjustment_id
 * @property int $product_variant_id
 * @property string $system_quantity
 * @property string $counted_quantity
 * @property string $quantity_delta
 * @property string $unit_cost
 * @property string $value_impact
 */
class StockAdjustmentItem extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'inv_stock_adjustment_items';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'stock_adjustment_id',
        'product_variant_id',
        'system_quantity',
        'counted_quantity',
        'quantity_delta',
        'unit_cost',
        'value_impact',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'system_quantity' => 'decimal:4',
            'counted_quantity' => 'decimal:4',
            'quantity_delta' => 'decimal:4',
            'unit_cost' => 'decimal:4',
            'value_impact' => 'decimal:4',
        ];
    }

    /**
     * Define the parent StockAdjustment document owning this line item.
     */
    public function stockAdjustment(): BelongsTo
    {
        return $this->belongsTo(StockAdjustment::class, 'stock_adjustment_id');
    }

    /**
     * Define the adjusted catalog product variant.
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}

