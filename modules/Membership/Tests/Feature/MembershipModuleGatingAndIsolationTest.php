<?php

declare(strict_types=1);

namespace Modules\Membership\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Membership\Enums\CheckInMethod;
use Modules\Membership\Enums\MembershipPlanType;
use Modules\Membership\Filament\MembershipPlugin;
use Modules\Membership\Filament\Pages\MembershipCheckInPage;
use Modules\Membership\Filament\Resources\MemberCheckInResource;
use Modules\Membership\Filament\Resources\MemberCheckInResource\Pages\ListMemberCheckIns;
use Modules\Membership\Filament\Resources\MembershipPlanResource;
use Modules\Membership\Filament\Resources\MembershipPlanResource\Pages\ListMembershipPlans;
use Modules\Membership\Filament\Resources\MemberSubscriptionResource;
use Modules\Membership\Filament\Resources\MemberSubscriptionResource\Pages\ListMemberSubscriptions;
use Modules\Membership\Models\MemberCheckIn;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Models\MemberSubscription;
use Modules\Membership\Services\MembershipCheckInService;
use Modules\Membership\Services\MembershipSubscriptionService;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Models\SaasModule;
use Tests\TestCase;

/**
 * Feature tests verifying MembershipPlugin registration, RequiresModule 403 gating, and cross-tenant isolation.
 */
class MembershipModuleGatingAndIsolationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure Gym Sehat accesses all Membership resources and page while Toko Maju receives 403 Forbidden.
     */
    public function test_requires_module_grants_gym_sehat_and_forbids_toko_maju_across_all_membership_routes(): void
    {
        /** Arrange seeded Gym Sehat (membership active) and Toko Maju (membership inactive). */
        $this->seed(DatabaseSeeder::class);

        $appPanel = Filament::getPanel('app');
        $this->assertTrue($appPanel->hasPlugin('membership'));
        $this->assertSame('membership', MembershipPlugin::make()->getId());

        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();
        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $resourceClasses = [
            MembershipPlanResource::class,
            MemberSubscriptionResource::class,
            MemberCheckInResource::class,
        ];

        /** Act & Assert 1: Gym Sehat owner accesses every Membership resource and MembershipCheckInPage. */
        $this->actingAs($owner2);
        Filament::setCurrentPanel($appPanel);
        Filament::setTenant($gymSehat, isQuiet: true);

        foreach ($resourceClasses as $resourceClass) {
            $this->assertTrue($resourceClass::canAccess());
            $this->get($resourceClass::getUrl('index', ['tenant' => $gymSehat]))->assertOk();
        }

        $seededSubscription = MemberSubscription::query()
            ->where('company_id', $gymSehat->getKey())
            ->firstOrFail();
        $this->get(MemberSubscriptionResource::getUrl('view', [
            'tenant' => $gymSehat,
            'record' => $seededSubscription,
        ]))->assertOk();

        $this->assertTrue(MembershipCheckInPage::canAccess());
        $this->get(MembershipCheckInPage::getUrl(['tenant' => $gymSehat]))->assertOk();

        $this->flushSession();

        /** Act & Assert 2: Toko Maju owner receives 403 Forbidden across all Membership routes. */
        $this->actingAs($owner1);
        Filament::setTenant($tokoMaju, isQuiet: true);

        foreach ($resourceClasses as $resourceClass) {
            $this->assertFalse($resourceClass::canAccess());
            $this->get($resourceClass::getUrl('index', ['tenant' => $tokoMaju]))->assertForbidden();
        }

        $this->assertFalse(MembershipCheckInPage::canAccess());
        $this->get(MembershipCheckInPage::getUrl(['tenant' => $tokoMaju]))->assertForbidden();
    }

    /**
     * Ensure plans, subscriptions, and check-ins remain strictly isolated per tenant even when both subscribe.
     */
    public function test_membership_resources_enforce_cross_tenant_isolation_when_both_tenants_are_active(): void
    {
        /** Arrange seeded Gym Sehat and enable membership on Toko Maju with isolated records. */
        $this->seed(DatabaseSeeder::class);

        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();
        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $membershipModule = SaasModule::query()->where('slug', 'membership')->firstOrFail();
        app(ActivateCompanyModulesAction::class)->execute($tokoMaju, [$membershipModule->getKey()]);

        $tokoBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $tokoContact = Contact::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();

        $tokoPlan = MembershipPlan::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'code' => 'TOKO-VIP-01',
            'name' => 'Member Toko Maju',
            'plan_type' => MembershipPlanType::Duration,
            'duration_days' => 30,
            'price' => '150000.0000',
            'allow_freeze' => false,
            'max_freeze_days' => 0,
            'is_active' => true,
        ]);

        $tokoSubscription = app(MembershipSubscriptionService::class)->subscribeOrRenew(
            contact: $tokoContact,
            plan: $tokoPlan,
            branchId: $tokoBranch->getKey(),
        );

        $tokoCheckIn = app(MembershipCheckInService::class)->checkInBySubscription(
            subscription: $tokoSubscription,
            method: CheckInMethod::Manual,
            branchId: $tokoBranch->getKey(),
        );

        $gymPlan = MembershipPlan::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->firstOrFail();
        $gymSubscription = MemberSubscription::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->firstOrFail();
        $gymCheckIn = MemberCheckIn::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->firstOrFail();

        /** Assert Gym Sehat sees only Gym Sehat records and gets 404 on Toko Maju URLs. */
        $this->actingAs($owner2);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($gymSehat, isQuiet: true);

        Livewire::test(ListMembershipPlans::class)
            ->assertCanSeeTableRecords([$gymPlan])
            ->assertCanNotSeeTableRecords([$tokoPlan]);

        Livewire::test(ListMemberSubscriptions::class)
            ->assertCanSeeTableRecords([$gymSubscription])
            ->assertCanNotSeeTableRecords([$tokoSubscription]);

        Livewire::test(ListMemberCheckIns::class)
            ->assertCanSeeTableRecords([$gymCheckIn])
            ->assertCanNotSeeTableRecords([$tokoCheckIn]);

        $this->get('/app/'.$gymSehat->slug.'/membership-plans/'.$tokoPlan->getKey().'/edit')->assertNotFound();
        $this->get('/app/'.$gymSehat->slug.'/member-subscriptions/'.$tokoSubscription->getKey())->assertNotFound();

        $this->flushSession();

        /** Assert Toko Maju sees only Toko Maju records. */
        $this->actingAs($owner1);
        Filament::setTenant($tokoMaju, isQuiet: true);

        Livewire::test(ListMembershipPlans::class)
            ->assertCanSeeTableRecords([$tokoPlan])
            ->assertCanNotSeeTableRecords([$gymPlan]);

        Livewire::test(ListMemberSubscriptions::class)
            ->assertCanSeeTableRecords([$tokoSubscription])
            ->assertCanNotSeeTableRecords([$gymSubscription]);

        Livewire::test(ListMemberCheckIns::class)
            ->assertCanSeeTableRecords([$tokoCheckIn])
            ->assertCanNotSeeTableRecords([$gymCheckIn]);
    }
}

