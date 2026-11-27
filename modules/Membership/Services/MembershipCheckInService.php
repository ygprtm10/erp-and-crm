<?php

declare(strict_types=1);

namespace Modules\Membership\Services;

use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Models\Branch;
use Modules\Membership\Enums\CheckInMethod;
use Modules\Membership\Enums\MembershipStatus;
use Modules\Membership\Models\MemberCheckIn;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Models\MemberSubscription;
use Throwable;

/**
 * Validates member eligibility, enforces concurrency-safe quota deduction, and records facility check-ins.
 */
class MembershipCheckInService
{
    private const DUPLICATE_CHECKIN_WINDOW_MINUTES = 15;

    /**
     * Verify a QR token within the specified tenant company and record a QR check-in visit.
     */
    public function checkInByQrToken(
        int $companyId,
        string $qrToken,
        ?int $branchId = null,
        ?int $checkedInBy = null,
        ?string $notes = null,
    ): MemberCheckIn {
        $trimmedToken = trim($qrToken);

        if ($trimmedToken === '') {
            throw new InvalidArgumentException('QR token cannot be empty.');
        }

        /** Enforce tenant isolation so a QR token from another company never resolves here. */
        $subscription = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('qr_token', $trimmedToken)
            ->first();

        if (! $subscription instanceof MemberSubscription) {
            throw new DomainException('Member QR token is invalid or does not belong to this company.');
        }

        return $this->checkInBySubscription(
            subscription: $subscription,
            method: CheckInMethod::QrScan,
            branchId: $branchId,
            checkedInBy: $checkedInBy,
            notes: $notes,
        );
    }

    /**
     * Lock the subscription, validate eligibility and duplicate sessions, deduct quota if applicable, and check in.
     */
    public function checkInBySubscription(
        MemberSubscription $subscription,
        CheckInMethod $method,
        ?int $branchId = null,
        ?int $checkedInBy = null,
        ?string $notes = null,
    ): MemberCheckIn {
        $committed = false;
        DB::beginTransaction();

        try {
            /** Lock the subscription row to prevent concurrent check-ins from double-spending visit quotas. */
            $locked = MemberSubscription::query()
                ->withoutGlobalScope('company')
                ->whereKey($subscription->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($branchId !== null) {
                $branchBelongs = Branch::query()
                    ->withoutGlobalScope('company')
                    ->where('company_id', $locked->company_id)
                    ->whereKey($branchId)
                    ->exists();

                if (! $branchBelongs) {
                    throw new InvalidArgumentException('Selected check-in branch does not belong to the subscription company.');
                }
            }

            if ($locked->status !== MembershipStatus::Active) {
                throw new DomainException("Membership subscription is [{$locked->status->value}] and cannot check in.");
            }

            $now = now();

            if ($locked->expires_at instanceof CarbonInterface && $locked->expires_at->lt($now)) {
                /** Persist automatic expiry transition before raising the rejection exception. */
                $locked->status = MembershipStatus::Expired;
                $locked->save();
                DB::commit();
                $committed = true;

                throw new DomainException('Membership subscription has expired.');
            }

            /** @var MembershipPlan $plan */
            $plan = MembershipPlan::query()
                ->withoutGlobalScope('company')
                ->whereKey($locked->membership_plan_id)
                ->firstOrFail();

            if ($plan->usesVisitQuota() && ($locked->remaining_visits ?? 0) <= 0) {
                throw new DomainException('Membership subscription has no remaining visit quota.');
            }

            $hasRecentOpenSession = MemberCheckIn::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $locked->company_id)
                ->where('subscription_id', $locked->getKey())
                ->whereNull('checked_out_at')
                ->where('checked_in_at', '>=', $now->copy()->subMinutes(self::DUPLICATE_CHECKIN_WINDOW_MINUTES))
                ->exists();

            if ($hasRecentOpenSession) {
                throw new DomainException('Member already has an active check-in session within the last 15 minutes.');
            }

            $visitsDeducted = $plan->usesVisitQuota() ? 1 : 0;

            if ($visitsDeducted > 0) {
                $locked->remaining_visits = ($locked->remaining_visits ?? 0) - $visitsDeducted;
            }

            $locked->total_visits_used += 1;
            $locked->save();

            $checkIn = MemberCheckIn::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $locked->company_id,
                    'subscription_id' => $locked->getKey(),
                    'contact_id' => $locked->contact_id,
                    'branch_id' => $branchId ?? $locked->branch_id,
                    'checked_in_at' => $now,
                    'checked_out_at' => null,
                    'method' => $method,
                    'visits_deducted' => $visitsDeducted,
                    'checked_in_by' => $checkedInBy,
                    'notes' => $notes,
                ]);

            DB::commit();
            $committed = true;

            return $checkIn;
        } catch (Throwable $exception) {
            if (! $committed) {
                DB::rollBack();
            }

            throw $exception;
        }
    }

    /**
     * Record the check-out timestamp for an open member check-in session.
     */
    public function checkOut(MemberCheckIn $checkIn): MemberCheckIn
    {
        return DB::transaction(function () use ($checkIn): MemberCheckIn {
            $locked = MemberCheckIn::query()
                ->withoutGlobalScope('company')
                ->whereKey($checkIn->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->checked_out_at !== null) {
                throw new DomainException('This check-in session has already been checked out.');
            }

            $locked->checked_out_at = now();
            $locked->save();

            return $locked->refresh();
        });
    }
}

