<?php

declare(strict_types=1);

namespace Modules\Membership\Listeners;

use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Contact;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Models\MemberSubscription;
use Modules\Membership\Services\MembershipSubscriptionService;
use Modules\Transaction\Events\OrderPaid;
use Modules\Transaction\Models\OrderLog;

/**
 * Automatically activates or renews member subscriptions when a paid order contains membership plan variants.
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
     * Provision or extend subscriptions idempotently for tenants with an active membership module.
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
        $alreadyLogged = OrderLog::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('order_id', $orderId)
            ->where('event', 'membership_activated')
            ->exists();

        if ($alreadyLogged) {
            return;
        }

        $alreadyLinked = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('last_order_id', $orderId)
            ->exists();

        if ($alreadyLinked) {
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

        DB::transaction(function () use ($order, $companyId, $orderId, $contact): void {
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

            OrderLog::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $companyId,
                    'order_id' => $orderId,
                    'event' => 'membership_activated',
                    'payload' => [
                        'contact_id' => $contact->getKey(),
                        'subscription_ids' => array_values(array_unique($activatedSubscriptionIds)),
                        'membership_plan_ids' => array_values(array_unique($activatedPlanIds)),
                    ],
                    'created_by' => null,
                ]);
        });
    }
}

