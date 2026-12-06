<?php

declare(strict_types=1);

namespace Modules\Transaction\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\ProductVariant;

/**
 * Line item inside a SalesReturn referencing the returned OrderItem and quantity using DECIMAL(19, 4).
 *
 * @property int $id
 * @property int $sales_return_id
 * @property int|null $order_item_id
 * @property int|null $product_variant_id
 * @property string $item_name
 * @property string $quantity
 * @property string $unit_price
 * @property string $subtotal
 */
class SalesReturnItem extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'trx_sales_return_items';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'sales_return_id',
        'order_item_id',
        'product_variant_id',
        'item_name',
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
     * Define the parent SalesReturn owning this item.
     */
    public function salesReturn(): BelongsTo
    {
        return $this->belongsTo(SalesReturn::class, 'sales_return_id');
    }

    /**
     * Define the originating OrderItem returned by the customer.
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    /**
     * Define the optional catalog ProductVariant returned.
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}

