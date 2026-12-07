<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\SubscriptionStatus;

/**
 * Represents a SaaS bundle or add-on module checkout paid to the Platform Midtrans gateway.
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $bundle_id
 * @property int|null $promo_code_id
 * @property string|null $promo_code_snapshot
 * @property string $order_number
 * @property array<int, int>|null $module_ids
 * @property string $amount
 * @property string|null $base_amount
 * @property string $bundle_promo_discount
 * @property string $promo_code_discount
 * @property int $duration_months
 * @property string|null $billing_cycle
 * @property SubscriptionStatus $status
 * @property MidtransPaymentMode $payment_mode
 * @property string|null $payment_channel
 * @property string|null $midtrans_snap_token
 * @property string|null $payment_url
 * @property string|null $qris_string
 * @property string|null $qris_url
 * @property string|null $va_bank
 * @property string|null $va_number
 * @property Carbon|null $payment_expires_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $cancelled_at
 */
class SaasSubscription extends Model
{
    use BelongsToCompany;

    /**
     * Default attribute values for new subscription invoices.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'payment_mode' => 'snap',
        'bundle_promo_discount' => '0.0000',
        'promo_code_discount' => '0.0000',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'bundle_id',
        'promo_code_id',
        'promo_code_snapshot',
        'order_number',
        'module_ids',
        'amount',
        'base_amount',
        'bundle_promo_discount',
        'promo_code_discount',
        'duration_months',
        'billing_cycle',
        'status',
        'payment_mode',
        'payment_channel',
        'midtrans_snap_token',
        'payment_url',
        'qris_string',
        'qris_url',
        'va_bank',
        'va_number',
        'payment_expires_at',
        'paid_at',
        'cancelled_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'module_ids' => 'array',
            'amount' => 'decimal:4',
            'base_amount' => 'decimal:4',
            'bundle_promo_discount' => 'decimal:4',
            'promo_code_discount' => 'decimal:4',
            'duration_months' => 'integer',
            'status' => SubscriptionStatus::class,
            'payment_mode' => MidtransPaymentMode::class,
            'payment_expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * Define the optional bundle purchased in this subscription checkout.
     */
    public function bundle(): BelongsTo
    {
        return $this->belongsTo(SaasBundle::class, 'bundle_id');
    }

    /**
     * Define the optional promo code applied to this subscription invoice.
     */
    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(SaasPromoCode::class, 'promo_code_id');
    }

    /**
     * Define the promo code redemption audit record tied to this subscription invoice.
     */
    public function promoRedemption(): HasOne
    {
        return $this->hasOne(SaasPromoCodeRedemption::class, 'subscription_invoice_id');
    }
}
