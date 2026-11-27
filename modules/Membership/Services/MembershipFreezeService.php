<?php

declare(strict_types=1);

namespace Modules\Membership\Services;

use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Membership\Enums\MembershipStatus;
use Modules\Membership\Models\MembershipFreezeLog;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Models\MemberSubscription;

/**
 * Handles temporary membership freeze and unfreeze workflows with automatic expiry extension.
 */
class MembershipFreezeService
{
    /**
     * Freeze an eligible active subscription and open a freeze audit log entry.
     */
    public function freezeSubscription(
        MemberSubscription $subscription,
        ?CarbonInterface $plannedUnfreezeAt,
        string $reason,
        ?int $userId = null,
    ): MemberSubscription {
        $trimmedReason = trim($reason);

        if ($trimmedReason === '') {
            throw new InvalidArgumentException('A freeze reason is required.');
        }

        if ($plannedUnfreezeAt instanceof CarbonInterface && $plannedUnfreezeAt->lte(now())) {
            throw new InvalidArgumentException('Planned unfreeze timestamp must be in the future.');
        }

        return DB::transaction(function () use ($subscription, $plannedUnfreezeAt, $trimmedReason, $userId): MemberSubscription {
            /** Lock the subscription row to enforce status and freeze quota atomically. */
            $locked = MemberSubscription::query()
                ->withoutGlobalScope('company')
                ->whereKey($subscription->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== MembershipStatus::Active) {
                throw new DomainException('Only active membership subscriptions can be frozen.');
            }

            /** @var MembershipPlan $plan */
            $plan = MembershipPlan::query()
                ->withoutGlobalScope('company')
                ->whereKey($locked->membership_plan_id)
                ->firstOrFail();

            if (! $plan->allow_freeze || $plan->max_freeze_days <= 0) {
                throw new DomainException('This membership plan does not allow freezing.');
            }

            if ($locked->total_frozen_days >= $plan->max_freeze_days) {
                throw new DomainException('Maximum cumulative freeze days for this subscription have been exhausted.');
            }

            $now = now();

            $locked->status = MembershipStatus::Frozen;
            $locked->frozen_at = $now;
            $locked->freeze_ends_at = $plannedUnfreezeAt;
            $locked->save();

            MembershipFreezeLog::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $locked->company_id,
                    'subscription_id' => $locked->getKey(),
                    'frozen_at' => $now,
                    'planned_unfreeze_at' => $plannedUnfreezeAt,
                    'unfrozen_at' => null,
                    'days_extended' => 0,
                    'reason' => $trimmedReason,
                    'created_by' => $userId,
                ]);

            return $locked->refresh();
        });
    }

    /**
     * Unfreeze a frozen subscription, extend expires_at within plan allowance, and close the freeze log.
     */
    public function unfreezeSubscription(MemberSubscription $subscription): MemberSubscription
    {
        return DB::transaction(function () use ($subscription): MemberSubscription {
            $locked = MemberSubscription::query()
                ->withoutGlobalScope('company')
                ->whereKey($subscription->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== MembershipStatus::Frozen) {
                throw new DomainException('Only frozen membership subscriptions can be unfrozen.');
            }

            /** @var MembershipPlan $plan */
            $plan = MembershipPlan::query()
                ->withoutGlobalScope('company')
                ->whereKey($locked->membership_plan_id)
                ->firstOrFail();

            $now = now();
            $frozenAt = $locked->frozen_at ?? $now;
            $elapsedDays = (int) max(0, floor($frozenAt->diffInDays($now, false)));
            $remainingAllowance = max(0, $plan->max_freeze_days - $locked->total_frozen_days);
            $daysExtended = min($elapsedDays, $remainingAllowance);

            if ($locked->expires_at instanceof CarbonInterface && $daysExtended > 0) {
                $locked->expires_at = $locked->expires_at->copy()->addDays($daysExtended);
            }

            $locked->total_frozen_days += $daysExtended;
            $locked->status = MembershipStatus::Active;
            $locked->frozen_at = null;
            $locked->freeze_ends_at = null;
            $locked->save();

            $openLog = MembershipFreezeLog::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $locked->company_id)
                ->where('subscription_id', $locked->getKey())
                ->whereNull('unfrozen_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($openLog instanceof MembershipFreezeLog) {
                $openLog->unfrozen_at = $now;
                $openLog->days_extended = $daysExtended;
                $openLog->save();
            }

            return $locked->refresh();
        });
    }
}

