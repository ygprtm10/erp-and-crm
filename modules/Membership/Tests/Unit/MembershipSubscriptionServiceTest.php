<?php

declare(strict_types=1);

namespace Modules\Membership\Tests\Unit;

use App\Models\Company;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Membership\Enums\MembershipPlanType;
use Modules\Membership\Enums\MembershipStatus;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Models\MemberSubscription;
use Modules\Membership\Services\MembershipSubscriptionService;
use Tests\TestCase;

/**
 * Unit tests verifying subscription enrollment, renewal accumulation, cancellation, and expiry sweeps.
 */
class MembershipSubscriptionServiceTest extends TestCase
{
    use RefreshDatabase;

    private MembershipSubscriptionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(MembershipSubscriptionService::class);
    }

    /**
     * Ensure subscribing a contact creates an active subscription, marks is_member, and generates unique tokens.
     */
    public function test_subscribe_creates_new_subscription_and_marks_contact_as_member(): void
    {
        Carbon::setTestNow('2026-11-01 09:00:00');

        try {
            $company = Company::factory()->create(['slug' => 'gym-alpha', 'business_type' => 'gym']);
            $branch = $this->createBranch($company, 'MAIN');
            $contact = $this->createContact($company, 'CUST-01', false);
            $plan = $this->createPlan($company, 'GYM-HYB', MembershipPlanType::Hybrid, 30, 12, true, 14);

            $subscription = $this->service->subscribeOrRenew($contact, $plan, $branch->getKey(), null, 1);

            $this->assertSame(MembershipStatus::Active, $subscription->status);
            $this->assertSame(12, $subscription->remaining_visits);
            $this->assertSame(0, $subscription->total_visits_used);
            $this->assertSame('2026-12-01 09:00:00', $subscription->expires_at?->format('Y-m-d H:i:s'));
            $this->assertSame(48, strlen($subscription->qr_token));
            $this->assertSame('MBR-00001', $subscription->member_code);
            $this->assertTrue($contact->refresh()->is_member);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Ensure renewing an existing active subscription accumulates remaining duration days and visit quota.
     */
    public function test_renew_accumulates_duration_and_visit_quota_on_active_subscription(): void
    {
        Carbon::setTestNow('2026-11-01 09:00:00');

        try {
            $company = Company::factory()->create(['slug' => 'gym-beta', 'business_type' => 'gym']);
            $contact = $this->createContact($company, 'CUST-02', true);
            $plan = $this->createPlan($company, 'GYM-HYB-2', MembershipPlanType::Hybrid, 30, 10, true, 14);

            $initial = $this->service->subscribeOrRenew($contact, $plan, null, null, 1);

            Carbon::setTestNow('2026-11-10 12:00:00');
            $renewed = $this->service->subscribeOrRenew($contact, $plan, null, null, 2);

            $this->assertSame($initial->getKey(), $renewed->getKey());
            $this->assertSame(30, $renewed->remaining_visits);
            $this->assertSame('2027-01-30 09:00:00', $renewed->expires_at?->format('Y-m-d H:i:s'));
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Ensure cross-tenant mismatch, invalid quantity, and inactive plan subscriptions are rejected.
     */
    public function test_subscribe_rejects_invalid_quantity_inactive_plan_and_cross_tenant_entities(): void
    {
        $companyA = Company::factory()->create(['slug' => 'gym-a', 'business_type' => 'gym']);
        $companyB = Company::factory()->create(['slug' => 'gym-b', 'business_type' => 'gym']);

        $contactA = $this->createContact($companyA, 'C-A', false);
        $contactB = $this->createContact($companyB, 'C-B', false);
        $branchB = $this->createBranch($companyB, 'BR-B');
        $activePlanA = $this->createPlan($companyA, 'PLAN-A', MembershipPlanType::Duration, 30, null, false, 0, true);
        $inactivePlanA = $this->createPlan($companyA, 'PLAN-OFF', MembershipPlanType::Duration, 30, null, false, 0, false);

        try {
            $this->service->subscribeOrRenew($contactA, $activePlanA, null, null, 0);
            $this->fail('Expected InvalidArgumentException for zero quantity.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->service->subscribeOrRenew($contactB, $activePlanA);
            $this->fail('Expected InvalidArgumentException for cross-company contact.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->service->subscribeOrRenew($contactA, $activePlanA, $branchB->getKey());
            $this->fail('Expected InvalidArgumentException for cross-company branch.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(DomainException::class);
        $this->service->subscribeOrRenew($contactA, $inactivePlanA);
    }

    /**
     * Ensure cancelSubscription transitions status to cancelled and guards against duplicate cancellation.
     */
    public function test_cancel_subscription_updates_status_and_prevents_double_cancel(): void
    {
        $company = Company::factory()->create(['slug' => 'gym-cancel', 'business_type' => 'gym']);
        $contact = $this->createContact($company, 'C-01', true);
        $plan = $this->createPlan($company, 'DUR-30', MembershipPlanType::Duration, 30, null, false, 0);

        $subscription = $this->service->subscribeOrRenew($contact, $plan);
        $cancelled = $this->service->cancelSubscription($subscription, 'Member relocated.');

        $this->assertSame(MembershipStatus::Cancelled, $cancelled->status);
        $this->assertSame('Member relocated.', $cancelled->notes);

        $this->expectException(DomainException::class);
        $this->service->cancelSubscription($cancelled);
    }

    /**
     * Ensure expireElapsedSubscriptions and the Artisan command sweep expired duration and depleted visit_quota plans.
     */
    public function test_expire_elapsed_subscriptions_and_artisan_command_mark_elapsed_records_expired(): void
    {
        $companyA = Company::factory()->create(['slug' => 'gym-exp-a', 'business_type' => 'gym']);
        $companyB = Company::factory()->create(['slug' => 'gym-exp-b', 'business_type' => 'gym']);

        $contactA = $this->createContact($companyA, 'EXP-A1', true);
        $contactA2 = $this->createContact($companyA, 'EXP-A2', true);
        $contactB = $this->createContact($companyB, 'EXP-B1', true);

        $durationPlanA = $this->createPlan($companyA, 'DUR-A', MembershipPlanType::Duration, 30, null, true, 10);
        $visitPlanA = $this->createPlan($companyA, 'VIS-A', MembershipPlanType::VisitQuota, null, 5, false, 0);
        $durationPlanB = $this->createPlan($companyB, 'DUR-B', MembershipPlanType::Duration, 30, null, false, 0);

        $elapsedDuration = MemberSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyA->getKey(),
            'contact_id' => $contactA->getKey(),
            'membership_plan_id' => $durationPlanA->getKey(),
            'member_code' => 'MBR-EXP-1',
            'qr_token' => bin2hex(random_bytes(24)),
            'status' => MembershipStatus::Active,
            'starts_at' => now()->subDays(40),
            'expires_at' => now()->subDay(),
        ]);

        $depletedVisit = MemberSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyA->getKey(),
            'contact_id' => $contactA2->getKey(),
            'membership_plan_id' => $visitPlanA->getKey(),
            'member_code' => 'MBR-EXP-2',
            'qr_token' => bin2hex(random_bytes(24)),
            'status' => MembershipStatus::Active,
            'starts_at' => now()->subDays(10),
            'expires_at' => null,
            'remaining_visits' => 0,
        ]);

        $stillActive = MemberSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyB->getKey(),
            'contact_id' => $contactB->getKey(),
            'membership_plan_id' => $durationPlanB->getKey(),
            'member_code' => 'MBR-ACT-1',
            'qr_token' => bin2hex(random_bytes(24)),
            'status' => MembershipStatus::Active,
            'starts_at' => now()->subDays(5),
            'expires_at' => now()->addDays(25),
        ]);

        $this->artisan('membership:expire-subscriptions', ['--company_id' => $companyA->getKey()])
            ->expectsOutput('Expired 2 membership subscription(s).')
            ->assertSuccessful();

        $this->assertSame(MembershipStatus::Expired, $elapsedDuration->refresh()->status);
        $this->assertSame(MembershipStatus::Expired, $depletedVisit->refresh()->status);
        $this->assertSame(MembershipStatus::Active, $stillActive->refresh()->status);
    }

    /**
     * Create a test branch without Filament tenant scope.
     */
    private function createBranch(Company $company, string $code): Branch
    {
        return Branch::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => $code,
            'name' => 'Branch '.$code,
            'is_main' => true,
        ]);
    }

    /**
     * Create a test CRM contact without Filament tenant scope.
     */
    private function createContact(Company $company, string $code, bool $isMember): Contact
    {
        return Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => $code,
            'name' => 'Member '.$code,
            'is_customer' => true,
            'is_vendor' => false,
            'is_member' => $isMember,
        ]);
    }

    /**
     * Create a test membership plan without Filament tenant scope.
     */
    private function createPlan(
        Company $company,
        string $code,
        MembershipPlanType $type,
        ?int $durationDays,
        ?int $visitQuota,
        bool $allowFreeze,
        int $maxFreezeDays,
        bool $isActive = true,
    ): MembershipPlan {
        return MembershipPlan::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => $code,
            'name' => 'Plan '.$code,
            'plan_type' => $type,
            'duration_days' => $durationDays,
            'visit_quota' => $visitQuota,
            'price' => '350000.0000',
            'allow_freeze' => $allowFreeze,
            'max_freeze_days' => $maxFreezeDays,
            'is_active' => $isActive,
        ]);
    }
}

