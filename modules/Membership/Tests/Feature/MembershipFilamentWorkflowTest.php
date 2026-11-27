<?php

declare(strict_types=1);

namespace Modules\Membership\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Membership\Enums\CheckInMethod;
use Modules\Membership\Enums\MembershipStatus;
use Modules\Membership\Filament\Pages\MembershipCheckInPage;
use Modules\Membership\Filament\Resources\MemberCheckInResource\Pages\ListMemberCheckIns;
use Modules\Membership\Filament\Resources\MemberSubscriptionResource\Pages\ListMemberSubscriptions;
use Modules\Membership\Filament\Resources\MemberSubscriptionResource\Pages\ViewMemberSubscription;
use Modules\Membership\Models\MemberCheckIn;
use Modules\Membership\Models\MembershipFreezeLog;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Models\MemberSubscription;
use Modules\Membership\Services\MembershipCheckInService;
use Tests\TestCase;

/**
 * Feature tests verifying Filament workflows for MemberSubscriptionResource, MembershipCheckInPage, and MemberCheckInResource.
 */
class MembershipFilamentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure registering, freezing, and unfreezing a member subscription works end-to-end via Filament actions.
     */
    public function test_member_subscription_register_freeze_and_unfreeze_actions_update_expiry_and_logs(): void
    {
        $this->seed(DatabaseSeeder::class);

        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->firstOrFail();
        $monthlyPlan = MembershipPlan::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $gymSehat->getKey())
            ->where('code', 'GYM-MONTHLY-30')
            ->firstOrFail();

        $newContact = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $gymSehat->getKey(),
            'code' => 'MEM-NEW-01',
            'name' => 'Bagus Setiawan',
            'phone' => '081344445555',
            'is_customer' => true,
            'is_vendor' => false,
            'is_member' => false,
        ]);

        $this->actingAs($owner2);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($gymSehat, isQuiet: true);

        /** Act 1: Register new member via ListMemberSubscriptions header action. */
        Livewire::test(ListMemberSubscriptions::class)
            ->callAction('registerOrRenewMember', data: [
                'contact_id' => $newContact->getKey(),
                'membership_plan_id' => $monthlyPlan->getKey(),
                'branch_id' => $branch->getKey(),
                'quantity' => 1,
            ])
            ->assertHasNoActionErrors();

        $subscription = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $gymSehat->getKey())
            ->where('contact_id', $newContact->getKey())
            ->firstOrFail();

        $this->assertSame(MembershipStatus::Active, $subscription->status);
        $this->assertTrue($newContact->refresh()->is_member);
        $originalExpiry = $subscription->expires_at?->copy();

        /** Act 2: Freeze the newly created subscription via table action. */
        Livewire::test(ListMemberSubscriptions::class)
            ->callAction(TestAction::make('freezeSubscription')->table($subscription), data: [
                'planned_unfreeze_at' => now()->addDays(7)->format('Y-m-d H:i:s'),
                'reason' => 'Cuti perjalanan keluarga',
            ])
            ->assertHasNoActionErrors();

        $subscription->refresh();
        $this->assertSame(MembershipStatus::Frozen, $subscription->status);

        $freezeLog = MembershipFreezeLog::query()
            ->withoutGlobalScope('company')
            ->where('subscription_id', $subscription->getKey())
            ->whereNull('unfrozen_at')
            ->firstOrFail();

        /** Simulate 4 elapsed freeze days before unfreezing on ViewMemberSubscription. */
        $subscription->update(['frozen_at' => now()->subDays(4)]);
        $freezeLog->update(['frozen_at' => now()->subDays(4)]);

        Livewire::test(ViewMemberSubscription::class, ['record' => $subscription->getKey()])
            ->callAction('unfreezeSubscription')
            ->assertHasNoActionErrors();

        $subscription->refresh();
        $freezeLog->refresh();

        $this->assertSame(MembershipStatus::Active, $subscription->status);
        $this->assertSame(4, $subscription->total_frozen_days);
        $this->assertSame(
            $originalExpiry?->addDays(4)->format('Y-m-d'),
            $subscription->expires_at?->format('Y-m-d'),
        );
        $this->assertNotNull($freezeLog->unfrozen_at);
        $this->assertSame(4, $freezeLog->days_extended);
    }

    /**
     * Ensure MembershipCheckInPage deducts visit quota, blocks frozen QR scans, and supports quick checkout.
     */
    public function test_membership_check_in_page_processes_qr_scan_rejects_frozen_and_checks_out(): void
    {
        $this->seed(DatabaseSeeder::class);

        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();

        $visitSub = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('qr_token', 'gym_demo_qr_member_002')
            ->firstOrFail();

        $frozenSub = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('qr_token', 'gym_demo_qr_member_003')
            ->firstOrFail();

        $this->actingAs($owner2);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($gymSehat, isQuiet: true);

        /** Act 1: Scan active visit-quota QR token on MembershipCheckInPage. */
        $page = Livewire::test(MembershipCheckInPage::class)
            ->assertOk()
            ->fillForm(['scan_code' => 'gym_demo_qr_member_002'])
            ->call('submitCheckIn')
            ->assertSee('Check-In Berhasil');

        $this->assertTrue($page->instance()->lastCheckInResult['success']);
        $this->assertSame(7, $visitSub->refresh()->remaining_visits);

        $createdCheckIn = MemberCheckIn::query()
            ->withoutGlobalScope('company')
            ->where('subscription_id', $visitSub->getKey())
            ->whereNull('checked_out_at')
            ->firstOrFail();

        /** Act 2: Scan frozen member QR token and assert rejection without creating check-in row. */
        $beforeFrozenCount = MemberCheckIn::query()
            ->withoutGlobalScope('company')
            ->where('subscription_id', $frozenSub->getKey())
            ->count();

        $page
            ->fillForm(['scan_code' => 'gym_demo_qr_member_003'])
            ->call('submitCheckIn')
            ->assertSee('Check-In Ditolak');

        $this->assertFalse($page->instance()->lastCheckInResult['success']);
        $this->assertSame(
            $beforeFrozenCount,
            MemberCheckIn::query()
                ->withoutGlobalScope('company')
                ->where('subscription_id', $frozenSub->getKey())
                ->count(),
        );

        /** Act 3: Trigger quick Check-Out from MembershipCheckInPage today's visits list. */
        $page->call('checkOutVisit', $createdCheckIn->getKey());

        $this->assertNotNull($createdCheckIn->refresh()->checked_out_at);
    }

    /**
     * Ensure MemberCheckInResource Check-Out table action populates checked_out_at.
     */
    public function test_member_check_in_resource_checkout_action_updates_checked_out_at(): void
    {
        $this->seed(DatabaseSeeder::class);

        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();
        $activeSub = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('qr_token', 'gym_demo_qr_member_001')
            ->firstOrFail();

        $openCheckIn = app(MembershipCheckInService::class)->checkInBySubscription(
            subscription: $activeSub,
            method: CheckInMethod::Manual,
            branchId: $activeSub->branch_id,
            checkedInBy: $owner2->getKey(),
        );

        $this->assertNull($openCheckIn->checked_out_at);

        $this->actingAs($owner2);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($gymSehat, isQuiet: true);

        Livewire::test(ListMemberCheckIns::class)
            ->callAction(TestAction::make('checkOut')->table($openCheckIn))
            ->assertHasNoActionErrors();

        $this->assertNotNull($openCheckIn->refresh()->checked_out_at);
    }
}

