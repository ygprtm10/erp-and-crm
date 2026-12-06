<?php

declare(strict_types=1);

namespace Modules\Transaction\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\ProductVariant;

/**
 * Line item snapshot inside a SalesQuote using strict DECIMAL(19, 4) quantity and pricing.
 *
 * @property int $id
 * @property int $sales_quote_id
 * @property int $product_variant_id
 * @property string $item_name
 * @property string $unit
 * @property string $quantity
 * @property string $unit_price
 * @property string $subtotal
 */
class SalesQuoteItem extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'trx_sales_quote_items';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'sales_quote_id',
        'product_variant_id',
        'item_name',
        'unit',
        'quantity',
        'unit_price',
        'subtotal',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'unit_price' => 'decimal:4',
            'subtotal' => 'decimal:4',
        ];
    }

    /**
     * Define the parent SalesQuote owning this line item.
     */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(SalesQuote::class, 'sales_quote_id');
    }

    /**
     * Define the referenced catalog product variant.
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}

