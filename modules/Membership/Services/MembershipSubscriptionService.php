<?php

declare(strict_types=1);

namespace Modules\Membership\Services;

use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Membership\Enums\MembershipPlanType;
use Modules\Membership\Enums\MembershipStatus;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Models\MemberSubscription;

/**
 * Manages member subscription enrollment, renewal accumulation, cancellation, and expiry sweeps.
 */
class MembershipSubscriptionService
{
    /**
     * Enroll a contact into a membership plan or extend their existing active subscription atomically.
     */
    public function subscribeOrRenew(
        Contact $contact,
        MembershipPlan $plan,
        ?int $branchId = null,
        ?int $orderId = null,
        int $quantity = 1,
    ): MemberSubscription {
        if ($quantity < 1) {
            throw new InvalidArgumentException('Subscription quantity must be at least 1.');
        }

        if ((int) $contact->company_id !== (int) $plan->company_id) {
            throw new InvalidArgumentException('Contact and membership plan must belong to the same company.');
        }

        if (! $plan->is_active) {
            throw new DomainException('Cannot subscribe to an inactive membership plan.');
        }

        $companyId = (int) $plan->company_id;

        if ($branchId !== null) {
            $branchBelongs = Branch::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->whereKey($branchId)
                ->exists();

            if (! $branchBelongs) {
                throw new InvalidArgumentException('Selected branch does not belong to the membership company.');
            }
        }

        return DB::transaction(function () use ($contact, $plan, $companyId, $branchId, $orderId, $quantity): MemberSubscription {
            /** Lock the contact row and mark is_member = true atomically. */
            $lockedContact = Contact::query()
                ->withoutGlobalScope('company')
                ->whereKey($contact->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedContact->is_member) {
                $lockedContact->is_member = true;
                $lockedContact->save();
            }

            /** Re-fetch the plan under transaction to read latest duration and quota definitions. */
            $lockedPlan = MembershipPlan::query()
                ->withoutGlobalScope('company')
                ->whereKey($plan->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            /** Lock any existing active subscription for the same contact and plan to safely accumulate entitlements. */
            $existing = MemberSubscription::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('contact_id', $lockedContact->getKey())
                ->where('membership_plan_id', $lockedPlan->getKey())
                ->where('status', MembershipStatus::Active->value)
                ->lockForUpdate()
                ->first();

            $daysToAdd = $lockedPlan->usesDuration() && ($lockedPlan->duration_days ?? 0) > 0
                ? $lockedPlan->duration_days * $quantity
                : 0;

            $visitsToAdd = $lockedPlan->usesVisitQuota() && ($lockedPlan->visit_quota ?? 0) > 0
                ? $lockedPlan->visit_quota * $quantity
                : 0;

            if ($existing instanceof MemberSubscription) {
                if ($daysToAdd > 0) {
                    $baseExpiresAt = ($existing->expires_at instanceof CarbonInterface && $existing->expires_at->isFuture())
                        ? $existing->expires_at->copy()
                        : now();
                    $existing->expires_at = $baseExpiresAt->addDays($daysToAdd);
                }

                if ($visitsToAdd > 0) {
                    $existing->remaining_visits = ($existing->remaining_visits ?? 0) + $visitsToAdd;
                }

                if ($orderId !== null) {
                    $existing->last_order_id = $orderId;
                }

                if ($branchId !== null) {
                    $existing->branch_id = $branchId;
                }

                $existing->save();

                return $existing->refresh();
            }

            $startsAt = now();
            $expiresAt = $daysToAdd > 0 ? $startsAt->copy()->addDays($daysToAdd) : null;
            $remainingVisits = $lockedPlan->usesVisitQuota() ? $visitsToAdd : null;

            return MemberSubscription::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $companyId,
                    'contact_id' => $lockedContact->getKey(),
                    'membership_plan_id' => $lockedPlan->getKey(),
                    'branch_id' => $branchId,
                    'last_order_id' => $orderId,
                    'member_code' => $this->generateUniqueMemberCode($companyId),
                    'qr_token' => $this->generateUniqueQrToken(),
                    'status' => MembershipStatus::Active,
                    'starts_at' => $startsAt,
                    'expires_at' => $expiresAt,
                    'remaining_visits' => $remainingVisits,
                    'total_visits_used' => 0,
                    'frozen_at' => null,
                    'freeze_ends_at' => null,
                    'total_frozen_days' => 0,
                ]);
        });
    }

    /**
     * Transition a subscription to cancelled status with an optional audit note.
     */
    public function cancelSubscription(MemberSubscription $subscription, ?string $reason = null): MemberSubscription
    {
        return DB::transaction(function () use ($subscription, $reason): MemberSubscription {
            $locked = MemberSubscription::query()
                ->withoutGlobalScope('company')
                ->whereKey($subscription->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === MembershipStatus::Cancelled) {
                throw new DomainException('Membership subscription is already cancelled.');
            }

            $locked->status = MembershipStatus::Cancelled;
            $trimmedReason = trim((string) $reason);

            if ($trimmedReason !== '') {
                $locked->notes = $locked->notes !== null && trim($locked->notes) !== ''
                    ? $locked->notes."\n".$trimmedReason
                    : $trimmedReason;
            }

            $locked->save();

            return $locked->refresh();
        });
    }

    /**
     * Mark all elapsed active subscriptions (past expires_at or depleted visit_quota) as expired.
     */
    public function expireElapsedSubscriptions(?int $companyId = null): int
    {
        return DB::transaction(function () use ($companyId): int {
            $now = now();

            $query = MemberSubscription::query()
                ->withoutGlobalScope('company')
                ->where('status', MembershipStatus::Active->value)
                ->where(function (Builder $subQuery) use ($now): void {
                    $subQuery
                        ->where(function (Builder $dateQuery) use ($now): void {
                            $dateQuery->whereNotNull('expires_at')
                                ->where('expires_at', '<', $now);
                        })
                        ->orWhere(function (Builder $quotaQuery): void {
                            $quotaQuery->whereNotNull('remaining_visits')
                                ->where('remaining_visits', '<=', 0)
                                ->whereHas('plan', function (Builder $planQuery): void {
                                    $planQuery->withoutGlobalScope('company')
                                        ->where('plan_type', MembershipPlanType::VisitQuota->value);
                                });
                        });
                });

            if ($companyId !== null) {
                $query->where('company_id', $companyId);
            }

            $ids = $query->lockForUpdate()->pluck('id')->all();

            if ($ids === []) {
                return 0;
            }

            return MemberSubscription::query()
                ->withoutGlobalScope('company')
                ->whereIn('id', $ids)
                ->update([
                    'status' => MembershipStatus::Expired->value,
                    'updated_at' => $now,
                ]);
        });
    }

    /**
     * Generate a sequential tenant-unique member code.
     */
    private function generateUniqueMemberCode(int $companyId): string
    {
        $sequence = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->count() + 1;

        do {
            $candidate = sprintf('MBR-%05d', $sequence);
            $exists = MemberSubscription::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('member_code', $candidate)
                ->exists();
            $sequence++;
        } while ($exists);

        return $candidate;
    }

    /**
     * Generate a cryptographically random unique QR token for facility check-in.
     */
    private function generateUniqueQrToken(): string
    {
        do {
            $token = bin2hex(random_bytes(24));
            $exists = MemberSubscription::query()
                ->withoutGlobalScope('company')
                ->where('qr_token', $token)
                ->exists();
        } while ($exists);

        return $token;
    }
}

