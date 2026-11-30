<?php

declare(strict_types=1);

namespace Modules\Transaction\Models;

use App\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Accounting\Models\Account;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Transaction\Enums\PaymentGatewayMode;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentTransactionStatus;

/**
 * Represents a manual, proof-verified, or BYOG Midtrans payment record settled against an order.
 *
 * @property int $id
 * @property int $company_id
 * @property int $order_id
 * @property int|null $account_id
 * @property int|null $company_bank_account_id
 * @property PaymentMethod $payment_method
 * @property PaymentGatewayMode $gateway_mode
 * @property MidtransPaymentMode|null $payment_mode
 * @property string|null $payment_channel
 * @property string $amount
 * @property string $gateway_fee_amount
 * @property string $platform_fee_amount
 * @property string $net_amount
 * @property Carbon|null $paid_at
 * @property string|null $gateway_reference
 * @property string|null $payment_url
 * @property string|null $snap_token
 * @property string|null $qris_string
 * @property string|null $qris_url
 * @property string|null $va_bank
 * @property string|null $va_number
 * @property Carbon|null $expires_at
 * @property string|null $proof_image_path
 * @property string|null $sender_name
 * @property string|null $sender_note
 * @property Carbon|null $proof_uploaded_at
 * @property int|null $verified_by
 * @property Carbon|null $verified_at
 * @property string|null $rejection_reason
 * @property PaymentTransactionStatus $status
 */
class Payment extends Model
{
    use BelongsToCompany;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'trx_payments';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'order_id',
        'account_id',
        'company_bank_account_id',
        'payment_method',
        'gateway_mode',
        'payment_mode',
        'payment_channel',
        'amount',
        'gateway_fee_amount',
        'platform_fee_amount',
        'net_amount',
        'paid_at',
        'gateway_reference',
        'payment_url',
        'snap_token',
        'qris_string',
        'qris_url',
        'va_bank',
        'va_number',
        'expires_at',
        'proof_image_path',
        'sender_name',
        'sender_note',
        'proof_uploaded_at',
        'verified_by',
        'verified_at',
        'rejection_reason',
        'status',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payment_method' => PaymentMethod::class,
            'gateway_mode' => PaymentGatewayMode::class,
            'payment_mode' => MidtransPaymentMode::class,
            'amount' => 'decimal:4',
            'gateway_fee_amount' => 'decimal:4',
            'platform_fee_amount' => 'decimal:4',
            'net_amount' => 'decimal:4',
            'paid_at' => 'datetime',
            'expires_at' => 'datetime',
            'proof_uploaded_at' => 'datetime',
            'verified_at' => 'datetime',
            'status' => PaymentTransactionStatus::class,
        ];
    }

    /**
     * Define the parent order settled by this payment.
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * Define the optional Accounting cash/bank account receiving this payment.
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    /**
     * Define the optional tenant manual receiving method (bank transfer or static QRIS) used for this payment.
     */
    public function manualPaymentMethod(): BelongsTo
    {
        return $this->belongsTo(CompanyBankAccount::class, 'company_bank_account_id');
    }

    /**
     * Define the tenant staff/owner user who verified or rejected a manual payment proof.
     */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
