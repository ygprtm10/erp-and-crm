<?php

declare(strict_types=1);

namespace Modules\Transaction\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\ProductVariant;

/**
 * Line item inside a PurchaseReturn referencing the returned PurchaseBillItem and quantity using DECIMAL(19, 4).
 *
 * @property int $id
 * @property int $purchase_return_id
 * @property int|null $purchase_bill_item_id
 * @property int|null $product_variant_id
 * @property string $item_name
 * @property string $quantity
 * @property string $unit_cost
 * @property string $subtotal
 */
class PurchaseReturnItem extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'trx_purchase_return_items';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'purchase_return_id',
        'purchase_bill_item_id',
        'product_variant_id',
        'item_name',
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
     * Define the parent PurchaseReturn owning this item.
     */
    public function purchaseReturn(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturn::class, 'purchase_return_id');
    }

    /**
     * Define the originating PurchaseBillItem returned to the supplier.
     */
    public function purchaseBillItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseBillItem::class, 'purchase_bill_item_id');
    }

    /**
     * Define the optional catalog ProductVariant returned.
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}

