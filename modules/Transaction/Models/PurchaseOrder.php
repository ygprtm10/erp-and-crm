<?php

declare(strict_types=1);

namespace Modules\Transaction\Models;

use App\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Traits\HasCompanyTags;
use Modules\Transaction\Enums\PurchaseOrderStatus;

/**
 * Non-posting Purchase Order header convertible into a Purchase Bill without impacting stock or journals while open.
 *
 * @property int $id
 * @property int $company_id
 * @property int $branch_id
 * @property int $contact_id
 * @property string $po_number
 * @property Carbon $po_date
 * @property Carbon|null $expected_date
 * @property PurchaseOrderStatus $status
 * @property string $subtotal
 * @property string $discount_amount
 * @property string $tax_amount
 * @property string $grand_total
 * @property string|null $notes
 * @property int|null $converted_bill_id
 * @property int|null $created_by
 */
class PurchaseOrder extends Model
{
    use BelongsToCompany;
    use HasCompanyTags;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'trx_purchase_orders';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'contact_id',
        'po_number',
        'po_date',
        'expected_date',
        'status',
        'subtotal',
        'discount_amount',
        'tax_amount',
        'grand_total',
        'notes',
        'converted_bill_id',
        'created_by',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'po_date' => 'date',
            'expected_date' => 'date',
            'status' => PurchaseOrderStatus::class,
            'subtotal' => 'decimal:4',
            'discount_amount' => 'decimal:4',
            'tax_amount' => 'decimal:4',
            'grand_total' => 'decimal:4',
        ];
    }

    /**
     * Define the receiving branch for this Purchase Order.
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /**
     * Define the supplier contact addressed by this Purchase Order.
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /**
     * Define the PurchaseBill generated when this Purchase Order was converted.
     */
    public function convertedBill(): BelongsTo
    {
        return $this->belongsTo(PurchaseBill::class, 'converted_bill_id');
    }

    /**
     * Define the user who created this Purchase Order.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Define line items ordered inside this Purchase Order.
     */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class, 'purchase_order_id');
    }
}

