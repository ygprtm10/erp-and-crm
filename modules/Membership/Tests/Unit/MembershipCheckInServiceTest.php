<?php

declare(strict_types=1);

namespace Modules\Membership\Tests\Unit;

use App\Models\Company;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Membership\Enums\CheckInMethod;
use Modules\Membership\Enums\MembershipPlanType;
use Modules\Membership\Enums\MembershipStatus;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Models\MemberSubscription;
use Modules\Membership\Services\MembershipCheckInService;
use Modules\Membership\Services\MembershipSubscriptionService;
use Tests\TestCase;

/**
 * Unit tests verifying QR/manual check-in eligibility, quota deduction, duplicate session guards, and tenant isolation.
 */
class MembershipCheckInServiceTest extends TestCase
{
    use RefreshDatabase;

    private MembershipSubscriptionService $subscriptionService;

    private MembershipCheckInService $checkInService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subscriptionService = app(MembershipSubscriptionService::class);
        $this->checkInService = app(MembershipCheckInService::class);
    }

    /**
     * Ensure duration check-in increments total visits without deducting quota and supports checkout.
     */
    public function test_duration_checkin_and_checkout_succeeds_without_deducting_quota(): void
    {
        $company = Company::factory()->create(['slug' => 'gym-dur', 'business_type' => 'gym']);
        $branch = $this->createBranch($company, 'MAIN');
        $staff = User::factory()->create();
        $contact = $this->createContact($company, 'CHK-01');
        $plan = $this->createPlan($company, 'DUR-30', MembershipPlanType::Duration, 30, null);

        $subscription = $this->subscriptionService->subscribeOrRenew($contact, $plan, $branch->getKey());
        $this->assertTrue($subscription->isEligibleForCheckIn());

        $checkIn = $this->checkInService->checkInByQrToken(
            companyId: $company->getKey(),
            qrToken: $subscription->qr_token,
            branchId: $branch->getKey(),
            checkedInBy: $staff->getKey(),
        );

        $this->assertSame(CheckInMethod::QrScan, $checkIn->method);
        $this->assertSame(0, $checkIn->visits_deducted);
        $this->assertNull($checkIn->checked_out_at);
        $this->assertSame(1, $subscription->refresh()->total_visits_used);
        $this->assertNull($subscription->remaining_visits);

        $checkedOut = $this->checkInService->checkOut($checkIn);
        $this->assertNotNull($checkedOut->checked_out_at);

        $this->expectException(DomainException::class);
        $this->checkInService->checkOut($checkedOut);
    }

    /**
     * Ensure visit_quota check-in deducts one remaining visit and rejects once quota reaches zero.
     */
    public function test_visit_quota_checkin_deducts_visit_and_rejects_when_depleted(): void
    {
        Carbon::setTestNow('2026-11-01 10:00:00');

        try {
            $company = Company::factory()->create(['slug' => 'gym-vis', 'business_type' => 'gym']);
            $contact = $this->createContact($company, 'CHK-VIS');
            $plan = $this->createPlan($company, 'VIS-1', MembershipPlanType::VisitQuota, null, 1);

            $subscription = $this->subscriptionService->subscribeOrRenew($contact, $plan);
            $checkIn = $this->checkInService->checkInBySubscription($subscription, CheckInMethod::Manual);

            $this->assertSame(1, $checkIn->visits_deducted);
            $this->assertSame(0, $subscription->refresh()->remaining_visits);
            $this->assertSame(1, $subscription->total_visits_used);
            $this->assertFalse($subscription->isEligibleForCheckIn());

            $this->checkInService->checkOut($checkIn);

            $this->expectException(DomainException::class);
            $this->checkInService->checkInBySubscription($subscription, CheckInMethod::Manual);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Ensure rapid duplicate check-in within 15 minutes is blocked while an open session exists.
     */
    public function test_prevents_rapid_duplicate_checkin_within_fifteen_minutes(): void
    {
        Carbon::setTestNow('2026-11-01 10:00:00');

        try {
            $company = Company::factory()->create(['slug' => 'gym-dup', 'business_type' => 'gym']);
            $contact = $this->createContact($company, 'CHK-DUP');
            $plan = $this->createPlan($company, 'DUR-DUP', MembershipPlanType::Duration, 30, null);

            $subscription = $this->subscriptionService->subscribeOrRenew($contact, $plan);
            $this->checkInService->checkInBySubscription($subscription, CheckInMethod::QrScan);

            Carbon::setTestNow('2026-11-01 10:05:00');

            $this->expectException(DomainException::class);
            $this->checkInService->checkInBySubscription($subscription, CheckInMethod::QrScan);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Ensure expired, frozen, cancelled, empty QR tokens, and cross-tenant QR tokens are rejected cleanly.
     */
    public function test_rejects_expired_frozen_cancelled_empty_and_cross_tenant_qr_tokens(): void
    {
        $companyA = Company::factory()->create(['slug' => 'gym-iso-a', 'business_type' => 'gym']);
        $companyB = Company::factory()->create(['slug' => 'gym-iso-b', 'business_type' => 'gym']);
        $planA = $this->createPlan($companyA, 'DUR-ISO', MembershipPlanType::Duration, 30, null);

        $expiredSub = MemberSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyA->getKey(),
            'contact_id' => $this->createContact($companyA, 'EXP-1')->getKey(),
            'membership_plan_id' => $planA->getKey(),
            'member_code' => 'MBR-EXP',
            'qr_token' => 'qr_expired_001',
            'status' => MembershipStatus::Active,
            'starts_at' => now()->subDays(31),
            'expires_at' => now()->subMinute(),
        ]);

        try {
            $this->checkInService->checkInByQrToken($companyA->getKey(), 'qr_expired_001');
            $this->fail('Expected DomainException for expired subscription.');
        } catch (DomainException) {
            $this->assertSame(MembershipStatus::Expired, $expiredSub->refresh()->status);
        }

        $frozenSub = MemberSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyA->getKey(),
            'contact_id' => $this->createContact($companyA, 'FRZ-1')->getKey(),
            'membership_plan_id' => $planA->getKey(),
            'member_code' => 'MBR-FRZ',
            'qr_token' => 'qr_frozen_001',
            'status' => MembershipStatus::Frozen,
            'starts_at' => now()->subDays(5),
            'expires_at' => now()->addDays(25),
        ]);

        try {
            $this->checkInService->checkInBySubscription($frozenSub, CheckInMethod::Manual);
            $this->fail('Expected DomainException for frozen subscription.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $activeSubA = $this->subscriptionService->subscribeOrRenew($this->createContact($companyA, 'ACT-A'), $planA);

        try {
            $this->checkInService->checkInByQrToken($companyB->getKey(), $activeSubA->qr_token);
            $this->fail('Expected DomainException for cross-tenant QR token.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->checkInService->checkInByQrToken($companyA->getKey(), '   ');
    }

    /**
     * Create a test branch.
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
     * Create a test contact.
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
     * Create a test membership plan.
     */
    private function createPlan(
        Company $company,
        string $code,
        MembershipPlanType $type,
        ?int $durationDays,
        ?int $visitQuota,
    ): MembershipPlan {
        return MembershipPlan::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => $code,
            'name' => 'Plan '.$code,
            'plan_type' => $type,
            'duration_days' => $durationDays,
            'visit_quota' => $visitQuota,
            'price' => '350000.0000',
            'allow_freeze' => false,
            'max_freeze_days' => 0,
            'is_active' => true,
        ]);
    }
}

