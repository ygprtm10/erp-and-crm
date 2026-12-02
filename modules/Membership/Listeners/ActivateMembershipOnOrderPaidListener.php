<?php

declare(strict_types=1);

namespace Modules\Membership\Listeners;

use App\Models\Company;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Contact;
use Modules\Membership\Enums\MembershipStatus;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Models\MemberSubscription;
use Modules\Membership\Services\MembershipSubscriptionService;
use Modules\Transaction\Events\OrderPaid;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderLog;

/**
 * Automatically activates or renews member subscriptions when a paid order settles registration, renewal, or plan items.
 */
class ActivateMembershipOnOrderPaidListener
{
    /**
     * Inject the MembershipSubscriptionService for atomic subscription provisioning.
     */
    public function __construct(
        private readonly MembershipSubscriptionService $subscriptionService,
    ) {}

    /**
     * Provision, activate, or extend subscriptions idempotently for tenants with an active membership module.
     */
    public function handle(OrderPaid $event): void
    {
        $order = $event->order->loadMissing([
            'company',
            'items' => static fn ($query) => $query->withoutGlobalScope('company'),
        ]);

        $company = $order->company;

        if (! $company instanceof Company || ! $company->hasActiveModule('membership')) {
            return;
        }

        if ($order->contact_id === null) {
            return;
        }

        $companyId = (int) $company->getKey();
        $orderId = (int) $order->getKey();

        /** Enforce order-level idempotency via order logs and subscription last_order_id. */
        if ($this->isOrderAlreadyProcessed($companyId, $orderId)) {
            return;
        }

        $contact = Contact::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->whereKey($order->contact_id)
            ->first();

        if (! $contact instanceof Contact) {
            return;
        }

        DB::transaction(function () use ($companyId, $orderId, $contact): void {
            /** Re-verify order idempotency inside transaction lock to prevent concurrent double extensions. */
            $lockedOrder = Order::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->whereKey($orderId)
                ->lockForUpdate()
                ->first();

            if (! $lockedOrder instanceof Order || $this->isOrderAlreadyProcessed($companyId, $orderId)) {
                return;
            }

            /** Case 1: Explicit renewal invoice targeting a specific existing subscription. */
            if ($lockedOrder->renewal_for_membership_id !== null) {
                $this->applyRenewalOrder($lockedOrder, $companyId, $orderId, $contact);

                return;
            }

            /** Case 2: Pending new member registration invoice linked via pending_renewal_order_id. */
            $pendingSubscription = MemberSubscription::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('pending_renewal_order_id', $orderId)
                ->lockForUpdate()
                ->first();

            if ($pendingSubscription instanceof MemberSubscription) {
                $this->activatePendingSubscription($pendingSubscription, $lockedOrder, $companyId, $orderId, $contact);

                return;
            }

            /** Case 3: Generic order (storefront/POS/manual invoice) containing membership plan variants. */
            $this->processGenericPlanVariantItems($lockedOrder, $companyId, $orderId, $contact);
        });
    }

    /**
     * Extend duration and/or visit quota for an existing subscription tied to a renewal invoice.
     */
    private function applyRenewalOrder(Order $order, int $companyId, int $orderId, Contact $contact): void
    {
        $subscription = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->whereKey((int) $order->renewal_for_membership_id)
            ->lockForUpdate()
            ->first();

        if (! $subscription instanceof MemberSubscription) {
            return;
        }

        $plan = MembershipPlan::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->whereKey($subscription->membership_plan_id)
            ->lockForUpdate()
            ->first();

        if (! $plan instanceof MembershipPlan) {
            return;
        }

        $this->ensureContactFlaggedAsMember($contact);
        $quantity = $this->resolveOrderQuantityForPlan($order, $plan);

        if ($plan->usesDuration() && ($plan->duration_days ?? 0) > 0) {
            $daysToAdd = $plan->duration_days * $quantity;
            $now = now();
            $baseEnd = ($subscription->expires_at instanceof CarbonInterface && $subscription->expires_at->gt($now))
                ? $subscription->expires_at->copy()
                : $now->copy();
            $subscription->expires_at = $baseEnd->addDays($daysToAdd);
        }

        if ($plan->usesVisitQuota() && ($plan->visit_quota ?? 0) > 0) {
            $visitsToAdd = $plan->visit_quota * $quantity;
            $subscription->remaining_visits = max(0, (int) ($subscription->remaining_visits ?? 0)) + $visitsToAdd;
        }

        $subscription->status = MembershipStatus::Active;
        $subscription->last_order_id = $orderId;
        $subscription->pending_renewal_order_id = null;
        $subscription->frozen_at = null;
        $subscription->freeze_ends_at = null;
        $subscription->save();

        $this->recordActivationLog($companyId, $orderId, $contact, [
            'mode' => 'renewal',
            'subscription_ids' => [$subscription->getKey()],
            'membership_plan_ids' => [$plan->getKey()],
        ]);
    }

    /**
     * Activate a newly registered pending subscription from its initial registration invoice.
     */
    private function activatePendingSubscription(
        MemberSubscription $subscription,
        Order $order,
        int $companyId,
        int $orderId,
        Contact $contact,
    ): void {
        $plan = MembershipPlan::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->whereKey($subscription->membership_plan_id)
            ->lockForUpdate()
            ->first();

        if (! $plan instanceof MembershipPlan) {
            return;
        }

        $this->ensureContactFlaggedAsMember($contact);
        $quantity = $this->resolveOrderQuantityForPlan($order, $plan);
        $startsAt = $subscription->starts_at instanceof CarbonInterface
            ? $subscription->starts_at->copy()
            : now();

        if ($plan->usesDuration() && ($plan->duration_days ?? 0) > 0) {
            $subscription->expires_at = $startsAt->copy()->addDays($plan->duration_days * $quantity);
        } else {
            $subscription->expires_at = null;
        }

        if ($plan->usesVisitQuota() && ($plan->visit_quota ?? 0) > 0) {
            $subscription->remaining_visits = $plan->visit_quota * $quantity;
        } else {
            $subscription->remaining_visits = null;
        }

        $subscription->starts_at = $startsAt;
        $subscription->status = MembershipStatus::Active;
        $subscription->last_order_id = $orderId;
        $subscription->pending_renewal_order_id = null;
        $subscription->save();

        $this->recordActivationLog($companyId, $orderId, $contact, [
            'mode' => 'registration',
            'subscription_ids' => [$subscription->getKey()],
            'membership_plan_ids' => [$plan->getKey()],
        ]);
    }

    /**
     * Enroll or renew subscriptions for generic orders matching membership product variants.
     */
    private function processGenericPlanVariantItems(Order $order, int $companyId, int $orderId, Contact $contact): void
    {
        $activatedSubscriptionIds = [];
        $activatedPlanIds = [];

        foreach ($order->items as $item) {
            $plan = MembershipPlan::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('product_variant_id', $item->product_variant_id)
                ->where('is_active', true)
                ->first();

            if (! $plan instanceof MembershipPlan) {
                continue;
            }

            $wholeQty = (int) bcadd((string) $item->qty, '0', 0);

            if ($wholeQty < 1) {
                continue;
            }

            $subscription = $this->subscriptionService->subscribeOrRenew(
                contact: $contact,
                plan: $plan,
                branchId: $order->branch_id,
                orderId: $orderId,
                quantity: $wholeQty,
            );

            $activatedSubscriptionIds[] = $subscription->getKey();
            $activatedPlanIds[] = $plan->getKey();
        }

        if ($activatedSubscriptionIds === []) {
            return;
        }

        $this->recordActivationLog($companyId, $orderId, $contact, [
            'mode' => 'variant_purchase',
            'subscription_ids' => array_values(array_unique($activatedSubscriptionIds)),
            'membership_plan_ids' => array_values(array_unique($activatedPlanIds)),
        ]);
    }

    /**
     * Check whether membership activation or renewal has already been recorded for the given order.
     */
    private function isOrderAlreadyProcessed(int $companyId, int $orderId): bool
    {
        $alreadyLogged = OrderLog::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('order_id', $orderId)
            ->where('event', 'membership_activated')
            ->exists();

        if ($alreadyLogged) {
            return true;
        }

        return MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('last_order_id', $orderId)
            ->exists();
    }

    /**
     * Resolve whole-unit package quantity from order items matching the plan's variant, defaulting to 1.
     */
    private function resolveOrderQuantityForPlan(Order $order, MembershipPlan $plan): int
    {
        $total = 0;

        foreach ($order->items as $item) {
            if ($plan->product_variant_id !== null && (int) $item->product_variant_id !== (int) $plan->product_variant_id) {
                continue;
            }

            $qty = (int) bcadd((string) $item->qty, '0', 0);

            if ($qty > 0) {
                $total += $qty;
            }
        }

        return max(1, $total);
    }

    /**
     * Lock and flag the CRM contact as an active member.
     */
    private function ensureContactFlaggedAsMember(Contact $contact): void
    {
        $lockedContact = Contact::query()
            ->withoutGlobalScope('company')
            ->whereKey($contact->getKey())
            ->lockForUpdate()
            ->first();

        if ($lockedContact instanceof Contact && ! $lockedContact->is_member) {
            $lockedContact->update(['is_member' => true]);
        }
    }

    /**
     * Record an immutable order log entry preventing duplicate membership activations on replayed events.
     *
     * @param  array<string, mixed>  $extraPayload
     */
    private function recordActivationLog(int $companyId, int $orderId, Contact $contact, array $extraPayload): void
    {
        OrderLog::query()
            ->withoutGlobalScope('company')
            ->create([
                'company_id' => $companyId,
                'order_id' => $orderId,
                'event' => 'membership_activated',
                'payload' => array_merge([
                    'contact_id' => $contact->getKey(),
                ], $extraPayload),
                'created_by' => null,
            ]);
    }
}
