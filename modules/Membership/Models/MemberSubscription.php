<?php

declare(strict_types=1);

namespace Modules\Membership\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Membership\Enums\MembershipStatus;
use Modules\Transaction\Models\Order;

/**
 * Tracks a member's active, frozen, expired, or cancelled membership subscription and quota balances.
 *
 * @property int $id
 * @property int $company_id
 * @property int $contact_id
 * @property int $membership_plan_id
 * @property int|null $branch_id
 * @property int|null $last_order_id
 * @property string $member_code
 * @property string $qr_token
 * @property MembershipStatus $status
 * @property Carbon $starts_at
 * @property Carbon|null $expires_at
 * @property int|null $remaining_visits
 * @property int $total_visits_used
 * @property Carbon|null $frozen_at
 * @property Carbon|null $freeze_ends_at
 * @property int $total_frozen_days
 * @property string|null $notes
 */
class MemberSubscription extends Model
{
    use BelongsToCompany;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'mem_subscriptions';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'contact_id',
        'membership_plan_id',
        'branch_id',
        'last_order_id',
        'member_code',
        'qr_token',
        'status',
        'starts_at',
        'expires_at',
        'remaining_visits',
        'total_visits_used',
        'frozen_at',
        'freeze_ends_at',
        'total_frozen_days',
        'notes',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => MembershipStatus::class,
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'remaining_visits' => 'integer',
            'total_visits_used' => 'integer',
            'frozen_at' => 'datetime',
            'freeze_ends_at' => 'datetime',
            'total_frozen_days' => 'integer',
        ];
    }

    /**
     * Define the CRM contact holding this subscription.
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /**
     * Define the membership plan backing this subscription.
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class, 'membership_plan_id');
    }

    /**
     * Define the optional home branch associated with this subscription.
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /**
     * Define the most recent transaction order that activated or renewed this subscription.
     */
    public function lastOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'last_order_id');
    }

    /**
     * Define freeze and unfreeze audit log entries for this subscription.
     */
    public function freezeLogs(): HasMany
    {
        return $this->hasMany(MembershipFreezeLog::class, 'subscription_id');
    }

    /**
     * Define facility check-in history entries recorded against this subscription.
     */
    public function checkIns(): HasMany
    {
        return $this->hasMany(MemberCheckIn::class, 'subscription_id');
    }

    /**
     * Determine whether the subscription has remaining visits when governed by a quota-based plan.
     */
    public function hasRemainingVisits(): bool
    {
        $plan = $this->relationLoaded('plan')
            ? $this->getRelation('plan')
            : $this->plan()->withoutGlobalScope('company')->first();

        if (! $plan instanceof MembershipPlan) {
            return false;
        }

        if (! $plan->usesVisitQuota()) {
            return true;
        }

        return ($this->remaining_visits ?? 0) > 0;
    }

    /**
     * Determine whether this subscription is currently eligible for facility check-in.
     */
    public function isEligibleForCheckIn(): bool
    {
        if ($this->status !== MembershipStatus::Active) {
            return false;
        }

        if ($this->expires_at !== null && $this->expires_at->lt(now())) {
            return false;
        }

        return $this->hasRemainingVisits();
    }
}

