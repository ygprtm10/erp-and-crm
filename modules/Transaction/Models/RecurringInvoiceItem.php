<?php

declare(strict_types=1);

namespace Modules\Transaction\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\ProductVariant;

/**
 * Line item template attached to a RecurringInvoice schedule with DECIMAL(19, 4) precision.
 *
 * @property int $id
 * @property int $recurring_invoice_id
 * @property int $product_variant_id
 * @property string $item_name
 * @property string $unit
 * @property string $quantity
 * @property string $unit_price
 */
class RecurringInvoiceItem extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'trx_recurring_invoice_items';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'recurring_invoice_id',
        'product_variant_id',
        'item_name',
        'unit',
        'quantity',
        'unit_price',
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
        ];
    }

    /**
     * Define the parent recurring invoice schedule.
     */
    public function recurringInvoice(): BelongsTo
    {
        return $this->belongsTo(RecurringInvoice::class, 'recurring_invoice_id');
    }

    /**
     * Define the referenced catalog product variant.
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}

