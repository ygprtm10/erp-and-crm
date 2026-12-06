<?php

declare(strict_types=1);

namespace Modules\Transaction\Models;

use App\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Accounting\Models\Account;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Traits\HasCompanyTags;
use Modules\Transaction\Enums\PurchaseBillStatus;

/**
 * Accounts Payable Purchase Bill tracking supplier liabilities, conditional stock-in, and AP settlements.
 *
 * @property int $id
 * @property int $company_id
 * @property int $branch_id
 * @property int $contact_id
 * @property int|null $purchase_order_id
 * @property string $bill_number
 * @property string|null $supplier_invoice_number
 * @property Carbon $bill_date
 * @property Carbon $due_date
 * @property PurchaseBillStatus $status
 * @property string $subtotal
 * @property string $discount_amount
 * @property string $tax_amount
 * @property string $grand_total
 * @property string $paid_amount
 * @property string $returned_credit_amount
 * @property int|null $expense_account_id
 * @property string|null $notes
 * @property int|null $created_by
 */
class PurchaseBill extends Model
{
    use BelongsToCompany;
    use HasCompanyTags;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'trx_purchase_bills';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'contact_id',
        'purchase_order_id',
        'bill_number',
        'supplier_invoice_number',
        'bill_date',
        'due_date',
        'status',
        'subtotal',
        'discount_amount',
        'tax_amount',
        'grand_total',
        'paid_amount',
        'returned_credit_amount',
        'expense_account_id',
        'notes',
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
            'bill_date' => 'date',
            'due_date' => 'date',
            'status' => PurchaseBillStatus::class,
            'subtotal' => 'decimal:4',
            'discount_amount' => 'decimal:4',
            'tax_amount' => 'decimal:4',
            'grand_total' => 'decimal:4',
            'paid_amount' => 'decimal:4',
            'returned_credit_amount' => 'decimal:4',
        ];
    }

    /**
     * Compute remaining unpaid balance on this bill net of payments and credit returns using strict bcmath precision.
     */
    public function remainingAmount(): string
    {
        $settled = bcadd((string) $this->paid_amount, (string) ($this->returned_credit_amount ?? '0.0000'), 4);
        $remaining = bcsub((string) $this->grand_total, $settled, 4);

        return bccomp($remaining, '0.0000', 4) > 0 ? $remaining : '0.0000';
    }

    /**
     * Determine whether this unpaid or partially paid bill is past its due date.
     */
    public function isOverdue(): bool
    {
        if (! in_array($this->status, [PurchaseBillStatus::Unpaid, PurchaseBillStatus::Partial], true)) {
            return false;
        }

        return $this->due_date !== null && $this->due_date->lt(now()->startOfDay());
    }

    /**
     * Define the receiving branch for this Purchase Bill.
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /**
     * Define the supplier contact billed on this Purchase Bill.
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /**
     * Define the optional originating Purchase Order.
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    /**
     * Define the optional COA expense/purchase account used for non-stock line items.
     */
    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'expense_account_id');
    }

    /**
     * Define the user who created this Purchase Bill.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Define line items belonging to this Purchase Bill.
     */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseBillItem::class, 'purchase_bill_id');
    }

    /**
     * Define Accounts Payable payments recorded against this Purchase Bill.
     */
    public function payments(): HasMany
    {
        return $this->hasMany(PurchasePayment::class, 'purchase_bill_id');
    }

    /**
     * Define supplier purchase returns recorded against this Purchase Bill.
     */
    public function purchaseReturns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class, 'purchase_bill_id');
    }
}

