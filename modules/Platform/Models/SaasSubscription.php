<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\SubscriptionStatus;

/**
 * Represents a SaaS bundle or add-on module checkout paid to the Platform Midtrans gateway.
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $bundle_id
 * @property string $order_number
 * @property array<int, int>|null $module_ids
 * @property string $amount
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
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'bundle_id',
        'order_number',
        'module_ids',
        'amount',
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
}
