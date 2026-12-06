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
use Modules\Accounting\Models\Journal;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Traits\HasCompanyTags;
use Modules\Transaction\Enums\ReturnSettlementMethod;

/**
 * Represents a Purchase Return against a supplier PurchaseBill with conditional stock deduction and AP journal posting.
 *
 * @property int $id
 * @property int $company_id
 * @property int $branch_id
 * @property int $purchase_bill_id
 * @property int $contact_id
 * @property string $return_number
 * @property Carbon $return_date
 * @property ReturnSettlementMethod $settlement_method
 * @property int|null $refund_account_id
 * @property string $total_amount
 * @property string|null $reason
 * @property int|null $journal_entry_id
 * @property int|null $created_by
 */
class PurchaseReturn extends Model
{
    use BelongsToCompany;
    use HasCompanyTags;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'trx_purchase_returns';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'purchase_bill_id',
        'contact_id',
        'return_number',
        'return_date',
        'settlement_method',
        'refund_account_id',
        'total_amount',
        'reason',
        'journal_entry_id',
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
            'return_date' => 'date',
            'settlement_method' => ReturnSettlementMethod::class,
            'total_amount' => 'decimal:4',
            'journal_entry_id' => 'integer',
        ];
    }

    /**
     * Define the branch from which returned goods are dispatched back to the supplier.
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /**
     * Define the originating supplier PurchaseBill.
     */
    public function purchaseBill(): BelongsTo
    {
        return $this->belongsTo(PurchaseBill::class, 'purchase_bill_id');
    }

    /**
     * Define the supplier contact linked to this Purchase Return.
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /**
     * Define the optional Cash/Bank COA account receiving supplier CashRefund proceeds.
     */
    public function refundAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'refund_account_id');
    }

    /**
     * Define the optional Accounting journal posted for this Purchase Return.
     */
    public function journal(): BelongsTo
    {
        return $this->belongsTo(Journal::class, 'journal_entry_id');
    }

    /**
     * Define the user who created this Purchase Return.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Define line items returned to the supplier.
     */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseReturnItem::class, 'purchase_return_id');
    }
}

