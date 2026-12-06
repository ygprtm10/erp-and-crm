<?php

declare(strict_types=1);

namespace Modules\Transaction\Models;

use App\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Accounting\Models\Account;

/**
 * Accounts Payable settlement payment made against a supplier PurchaseBill.
 *
 * @property int $id
 * @property int $company_id
 * @property int $purchase_bill_id
 * @property string $payment_number
 * @property Carbon $payment_date
 * @property string $amount
 * @property int|null $payment_account_id
 * @property string $payment_method
 * @property string|null $reference_number
 * @property string|null $notes
 * @property int|null $created_by
 */
class PurchasePayment extends Model
{
    use BelongsToCompany;

    /**
     * Supported payment methods for supplier bill settlements.
     *
     * @var array<string, string>
     */
    public const METHOD_OPTIONS = [
        'bank_transfer' => 'Transfer Bank',
        'cash' => 'Tunai (Kas)',
        'qris' => 'QRIS',
        'giro' => 'Giro / Cek',
    ];

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'trx_purchase_payments';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'purchase_bill_id',
        'payment_number',
        'payment_date',
        'amount',
        'payment_account_id',
        'payment_method',
        'reference_number',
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
            'payment_date' => 'date',
            'amount' => 'decimal:4',
        ];
    }

    /**
     * Define the PurchaseBill settled by this payment.
     */
    public function purchaseBill(): BelongsTo
    {
        return $this->belongsTo(PurchaseBill::class, 'purchase_bill_id');
    }

    /**
     * Define the optional Cash/Bank COA account credited for this payment.
     */
    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'payment_account_id');
    }

    /**
     * Define the user who recorded this payment.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

