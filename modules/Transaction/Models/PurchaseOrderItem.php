<?php

declare(strict_types=1);

namespace Modules\Transaction\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\ProductVariant;

/**
 * Line item inside a PurchaseOrder using strict DECIMAL(19, 4) quantity and unit cost.
 *
 * @property int $id
 * @property int $purchase_order_id
 * @property int|null $product_variant_id
 * @property string $item_name
 * @property string $unit
 * @property string $quantity
 * @property string $unit_cost
 * @property string $subtotal
 */
class PurchaseOrderItem extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'trx_purchase_order_items';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'purchase_order_id',
        'product_variant_id',
        'item_name',
        'unit',
        'quantity',
        'unit_cost',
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
            'unit_cost' => 'decimal:4',
            'subtotal' => 'decimal:4',
        ];
    }

    /**
     * Define the parent PurchaseOrder owning this line item.
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    /**
     * Define the optional catalog product variant referenced by this item.
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}

