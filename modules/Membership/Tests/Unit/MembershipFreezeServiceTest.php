<?php

declare(strict_types=1);

namespace Modules\Membership\Tests\Unit;

use App\Models\Company;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Modules\Core\Models\Contact;
use Modules\Membership\Enums\MembershipPlanType;
use Modules\Membership\Enums\MembershipStatus;
use Modules\Membership\Models\MembershipFreezeLog;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Services\MembershipFreezeService;
use Modules\Membership\Services\MembershipSubscriptionService;
use Tests\TestCase;

/**
 * Unit tests verifying membership freeze rules, quota limits, unfreeze date extension, and audit logs.
 */
class MembershipFreezeServiceTest extends TestCase
{
    use RefreshDatabase;

    private MembershipSubscriptionService $subscriptionService;

    private MembershipFreezeService $freezeService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subscriptionService = app(MembershipSubscriptionService::class);
        $this->freezeService = app(MembershipFreezeService::class);
    }

    /**
     * Ensure freezing and unfreezing extends expires_at accurately and closes the freeze audit log.
     */
    public function test_freeze_and_unfreeze_extends_expiry_and_records_audit_log(): void
    {
        Carbon::setTestNow('2026-11-01 08:00:00');

        try {
            $company = Company::factory()->create(['slug' => 'gym-freeze', 'business_type' => 'gym']);
            $staff = User::factory()->create();
            $contact = $this->createContact($company, 'FRZ-01');
            $plan = $this->createPlan($company, 'FRZ-PLAN', true, 14);

            $subscription = $this->subscriptionService->subscribeOrRenew($contact, $plan);
            $originalExpiry = $subscription->expires_at?->copy();

            $frozen = $this->freezeService->freezeSubscription(
                subscription: $subscription,
                plannedUnfreezeAt: now()->addDays(7),
                reason: 'Travel abroad',
                userId: $staff->getKey(),
            );

            $this->assertSame(MembershipStatus::Frozen, $frozen->status);
            $this->assertNotNull($frozen->frozen_at);
            $this->assertSame('2026-11-08 08:00:00', $frozen->freeze_ends_at?->format('Y-m-d H:i:s'));

            Carbon::setTestNow('2026-11-06 08:00:00');
            $unfrozen = $this->freezeService->unfreezeSubscription($frozen);

            $this->assertSame(MembershipStatus::Active, $unfrozen->status);
            $this->assertNull($unfrozen->frozen_at);
            $this->assertNull($unfrozen->freeze_ends_at);
            $this->assertSame(5, $unfrozen->total_frozen_days);
            $this->assertSame(
                $originalExpiry?->addDays(5)->format('Y-m-d H:i:s'),
                $unfrozen->expires_at?->format('Y-m-d H:i:s'),
            );

            $log = MembershipFreezeLog::query()
                ->withoutGlobalScope('company')
                ->where('subscription_id', $subscription->getKey())
                ->firstOrFail();

            $this->assertSame(5, $log->days_extended);
            $this->assertNotNull($log->unfrozen_at);
            $this->assertSame('Travel abroad', $log->reason);
            $this->assertSame($staff->getKey(), $log->created_by);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Ensure unfreeze extension is capped by max_freeze_days and blocks further freezes once exhausted.
     */
    public function test_unfreeze_clamps_extension_to_max_freeze_days_and_blocks_subsequent_freeze(): void
    {
        Carbon::setTestNow('2026-11-01 08:00:00');

        try {
            $company = Company::factory()->create(['slug' => 'gym-cap', 'business_type' => 'gym']);
            $contact = $this->createContact($company, 'FRZ-CAP');
            $plan = $this->createPlan($company, 'CAP-PLAN', true, 7);

            $subscription = $this->subscriptionService->subscribeOrRenew($contact, $plan);
            $originalExpiry = $subscription->expires_at?->copy();

            $frozen = $this->freezeService->freezeSubscription($subscription, null, 'Medical leave');

            Carbon::setTestNow('2026-11-15 08:00:00');
            $unfrozen = $this->freezeService->unfreezeSubscription($frozen);

            $this->assertSame(7, $unfrozen->total_frozen_days);
            $this->assertSame(
                $originalExpiry?->addDays(7)->format('Y-m-d H:i:s'),
                $unfrozen->expires_at?->format('Y-m-d H:i:s'),
            );

            $this->expectException(DomainException::class);
            $this->freezeService->freezeSubscription($unfrozen, null, 'Second leave');
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Ensure freeze rejects disallowed plans, invalid inputs, and invalid status transitions.
     */
    public function test_freeze_and_unfreeze_reject_disallowed_plans_and_invalid_states(): void
    {
        $company = Company::factory()->create(['slug' => 'gym-no-freeze', 'business_type' => 'gym']);
        $contact = $this->createContact($company, 'NO-FRZ');
        $noFreezePlan = $this->createPlan($company, 'NO-FRZ-PLAN', false, 0);
        $freezePlan = $this->createPlan($company, 'YES-FRZ-PLAN', true, 10);

        $subNoFreeze = $this->subscriptionService->subscribeOrRenew($contact, $noFreezePlan);
        $subActive = $this->subscriptionService->subscribeOrRenew($contact, $freezePlan);

        try {
            $this->freezeService->freezeSubscription($subNoFreeze, null, 'Requested leave');
            $this->fail('Expected DomainException when plan disallows freeze.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->freezeService->freezeSubscription($subActive, null, '   ');
            $this->fail('Expected InvalidArgumentException when freeze reason is empty.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->freezeService->freezeSubscription($subActive, now()->subHour(), 'Past date');
            $this->fail('Expected InvalidArgumentException when planned unfreeze is in the past.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(DomainException::class);
        $this->freezeService->unfreezeSubscription($subActive);
    }

    /**
     * Create a test member contact.
     */
    private function createContact(Company $company, string $code): Contact
    {
        return Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => $code,
            'name' => 'Member '.$code,
            'is_customer' => true,
            'is_vendor' => false,
            'is_member' => true,
        ]);
    }

    /**
     * Create a duration plan with configurable freeze allowance.
     */
    private function createPlan(Company $company, string $code, bool $allowFreeze, int $maxFreezeDays): MembershipPlan
    {
        return MembershipPlan::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => $code,
            'name' => 'Plan '.$code,
            'plan_type' => MembershipPlanType::Duration,
            'duration_days' => 30,
            'visit_quota' => null,
            'price' => '350000.0000',
            'allow_freeze' => $allowFreeze,
            'max_freeze_days' => $maxFreezeDays,
            'is_active' => true,
        ]);
    }
}

