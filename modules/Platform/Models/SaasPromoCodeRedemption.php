<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Records a company's redemption of a SaaS subscription promo code tied to a SUB-* invoice.
 *
 * @property int $id
 * @property int $promo_code_id
 * @property int $company_id
 * @property int|null $user_id
 * @property int|null $subscription_invoice_id
 * @property string $discount_amount
 * @property Carbon $redeemed_at
 */
class SaasPromoCodeRedemption extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'promo_code_id',
        'company_id',
        'user_id',
        'subscription_invoice_id',
        'discount_amount',
        'redeemed_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'discount_amount' => 'decimal:4',
            'redeemed_at' => 'datetime',
        ];
    }

    /**
     * Define the parent SaaS promo code.
     */
    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(SaasPromoCode::class, 'promo_code_id');
    }

    /**
     * Define the tenant company that redeemed the promo code.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    /**
     * Define the optional user who applied the promo code at checkout.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Define the associated SUB-* subscription invoice.
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(SaasSubscription::class, 'subscription_invoice_id');
    }
}
