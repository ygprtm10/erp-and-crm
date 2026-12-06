<?php

declare(strict_types=1);

namespace Modules\Membership\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Core\Models\Contact;
use Modules\Membership\Filament\Pages\MembershipCheckInPage;
use Modules\Membership\Filament\Resources\MemberCheckInResource;
use Modules\Membership\Filament\Resources\MembershipPlanResource;
use Modules\Membership\Filament\Resources\MemberSubscriptionResource;
use Modules\Membership\Filament\Resources\MemberSubscriptionResource\Pages\ListMemberSubscriptions;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Models\MemberSubscription;
use Modules\Platform\Enums\BusinessType;
use Modules\Platform\Filament\Admin\Resources\CompanyResource\Pages\EditCompany;
use Modules\Platform\Filament\Admin\Resources\CompanyResource\Pages\ListCompanies;
use Modules\Platform\Filament\Admin\Resources\CompanyResource\Pages\ViewCompany;
use Tests\TestCase;

/**
 * Feature tests verifying dynamic industry-aware Membership UI across Kost, Gym, Bimbel, Hybrid, and Backoffice switching.
 */
class BusinessTypeMembershipUiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Filament panel and tenant context after each test case.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);
        Filament::setCurrentPanel(Filament::getDefaultPanel());

        parent::tearDown();
    }

    /**
     * Ensure Kost Harmoni sees Manajemen Kost menus, hides & forbids check-in routes (403), shows Nomor Kamar, and hides Sisa Kuota.
     */
    public function test_kost_harmoni_displays_kost_ui_and_blocks_check_in_routes(): void
    {
        $this->seed(DatabaseSeeder::class);

        $kostOwner = User::query()->where('email', 'kost@test.com')->firstOrFail();
        $kostHarmoni = Company::query()->where('slug', 'kost-harmoni')->firstOrFail();

        $this->assertSame(BusinessType::Kost, $kostHarmoni->business_type);

        /** Assert sidebar navigation shows Manajemen Kost with Tipe & Tarif Kamar and Penghuni & Sewa only. */
        $this->actingAs($kostOwner)
            ->get('/app/'.$kostHarmoni->slug)
            ->assertOk();

        $navigation = $this->extractNavigationMap(Filament::getNavigation());

        $this->assertArrayHasKey('Manajemen Kost', $navigation);
        $this->assertSame(
            ['Tipe & Tarif Kamar', 'Penghuni & Sewa'],
            array_keys($navigation['Manajemen Kost']),
        );
        $this->assertArrayNotHasKey('Membership', $navigation);

        $allLabels = array_merge(...array_map('array_keys', array_values($navigation)));
        $this->assertNotContains('Meja Check-In', $allLabels);
        $this->assertNotContains('Meja Check-In Member', $allLabels);
        $this->assertNotContains('Riwayat Check-In', $allLabels);

        /** Assert check-in page and history resource return 403 Forbidden while plans and subscriptions return 200 OK. */
        $this->get('/app/'.$kostHarmoni->slug.'/membership-check-in-page')->assertForbidden();
        $this->get('/app/'.$kostHarmoni->slug.'/member-check-ins')->assertForbidden();
        $this->get('/app/'.$kostHarmoni->slug.'/membership-plans')->assertOk();
        $this->get('/app/'.$kostHarmoni->slug.'/member-subscriptions')->assertOk();

        /** Assert ListMemberSubscriptions shows Tambah Penghuni Baru, Nomor Kamar column, and hides Sisa Kuota column. */
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($kostHarmoni, isQuiet: true);

        $this->assertFalse(MembershipCheckInPage::canAccess());
        $this->assertFalse(MembershipCheckInPage::shouldRegisterNavigation());
        $this->assertFalse(MemberCheckInResource::canAccess());
        $this->assertFalse(MemberCheckInResource::shouldRegisterNavigation());

        Livewire::test(ListMemberSubscriptions::class)
            ->assertOk()
            ->assertActionHasLabel('registerOrRenewMember', 'Tambah Penghuni Baru')
            ->assertTableColumnVisible('unit_label')
            ->assertTableColumnHidden('remaining_visits')
            ->assertSee('Nomor Kamar')
            ->assertDontSee('Sisa Kuota');

        /** Assert registering a new resident stores the optional room number label without schema changes. */
        $plan = MembershipPlan::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->firstOrFail();

        $newResident = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $kostHarmoni->getKey(),
            'code' => 'KST-NEW-09',
            'name' => 'Dimas Saputra',
            'phone' => '081355559999',
            'is_customer' => true,
            'is_vendor' => false,
            'is_member' => false,
        ]);

        Livewire::test(ListMemberSubscriptions::class)
            ->callAction('registerOrRenewMember', data: [
                'contact_id' => $newResident->getKey(),
                'membership_plan_id' => $plan->getKey(),
                'unit_label' => 'Kamar B-05',
                'quantity' => 1,
            ])
            ->assertHasNoActionErrors();

        $createdSub = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->where('contact_id', $newResident->getKey())
            ->firstOrFail();

        $this->assertSame('Kamar B-05', $createdSub->notes);
    }

    /**
     * Ensure Gym Sehat sees Membership Gym menus (all 200 OK), shows Sisa Kuota, and hides unit_label.
     */
    public function test_gym_sehat_displays_gym_ui_with_quota_visible_and_unit_hidden(): void
    {
        $this->seed(DatabaseSeeder::class);

        $gymOwner = User::query()->where('email', 'owner2@test.com')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();

        $this->assertSame(BusinessType::Gym, $gymSehat->business_type);

        $this->actingAs($gymOwner)
            ->get('/app/'.$gymSehat->slug)
            ->assertOk();

        $navigation = $this->extractNavigationMap(Filament::getNavigation());

        $this->assertArrayHasKey('Membership Gym', $navigation);
        $this->assertSame(
            ['Meja Check-In Gym', 'Paket Membership', 'Member Aktif', 'Riwayat Check-In'],
            array_keys($navigation['Membership Gym']),
        );

        $this->get('/app/'.$gymSehat->slug.'/membership-check-in-page')->assertOk();
        $this->get('/app/'.$gymSehat->slug.'/membership-plans')->assertOk();
        $this->get('/app/'.$gymSehat->slug.'/member-subscriptions')->assertOk();
        $this->get('/app/'.$gymSehat->slug.'/member-check-ins')->assertOk();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($gymSehat, isQuiet: true);

        Livewire::test(ListMemberSubscriptions::class)
            ->assertOk()
            ->assertActionHasLabel('registerOrRenewMember', 'Daftar Member Baru')
            ->assertTableColumnVisible('remaining_visits')
            ->assertTableColumnHidden('unit_label')
            ->assertSee('Sisa Kuota')
            ->assertDontSee('Unit / Kamar / Kelas');
    }

    /**
     * Ensure Bimbel Cerdas sees Akademik & Siswa menus (all 200 OK) with Kelas / Program and Sisa Pertemuan columns.
     */
    public function test_bimbel_cerdas_displays_academic_ui_with_class_and_session_quota_columns(): void
    {
        $this->seed(DatabaseSeeder::class);

        $bimbelOwner = User::query()->where('email', 'bimbel@test.com')->firstOrFail();
        $bimbelCerdas = Company::query()->where('slug', 'bimbel-cerdas')->firstOrFail();

        $this->assertSame(BusinessType::Bimbel, $bimbelCerdas->business_type);

        $this->actingAs($bimbelOwner)
            ->get('/app/'.$bimbelCerdas->slug)
            ->assertOk();

        $navigation = $this->extractNavigationMap(Filament::getNavigation());

        $this->assertArrayHasKey('Akademik & Siswa', $navigation);
        $this->assertSame(
            ['Absensi Pertemuan', 'Program & Paket Bimbel', 'Siswa Terdaftar', 'Riwayat Absensi'],
            array_keys($navigation['Akademik & Siswa']),
        );

        $this->get('/app/'.$bimbelCerdas->slug.'/membership-check-in-page')->assertOk();
        $this->get('/app/'.$bimbelCerdas->slug.'/membership-plans')->assertOk();
        $this->get('/app/'.$bimbelCerdas->slug.'/member-subscriptions')->assertOk();
        $this->get('/app/'.$bimbelCerdas->slug.'/member-check-ins')->assertOk();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($bimbelCerdas, isQuiet: true);

        Livewire::test(ListMemberSubscriptions::class)
            ->assertOk()
            ->assertActionHasLabel('registerOrRenewMember', 'Daftarkan Siswa Baru')
            ->assertTableColumnVisible('unit_label')
            ->assertTableColumnVisible('remaining_visits')
            ->assertSee('Kelas / Program')
            ->assertSee('Sisa Pertemuan');
    }

    /**
     * Ensure Nusantara Group (hybrid) displays the neutral Membership profile with all menus and columns active.
     */
    public function test_nusantara_group_displays_neutral_hybrid_membership_ui(): void
    {
        $this->seed(DatabaseSeeder::class);

        $enterpriseOwner = User::query()->where('email', 'enterprise@test.com')->firstOrFail();
        $nusantara = Company::query()->where('slug', 'nusantara-group')->firstOrFail();

        $this->assertSame(BusinessType::Hybrid, $nusantara->business_type);

        $this->actingAs($enterpriseOwner)
            ->get('/app/'.$nusantara->slug)
            ->assertOk();

        $navigation = $this->extractNavigationMap(Filament::getNavigation());

        $this->assertArrayHasKey('Membership', $navigation);
        $this->assertSame(
            ['Meja Check-In Member', 'Paket Membership', 'Langganan Member', 'Riwayat Check-In'],
            array_keys($navigation['Membership']),
        );

        $this->get('/app/'.$nusantara->slug.'/membership-check-in-page')->assertOk();
        $this->get('/app/'.$nusantara->slug.'/membership-plans')->assertOk();
        $this->get('/app/'.$nusantara->slug.'/member-subscriptions')->assertOk();
        $this->get('/app/'.$nusantara->slug.'/member-check-ins')->assertOk();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($nusantara, isQuiet: true);

        Livewire::test(ListMemberSubscriptions::class)
            ->assertOk()
            ->assertActionHasLabel('registerOrRenewMember', 'Daftar Member Baru')
            ->assertTableColumnVisible('unit_label')
            ->assertTableColumnVisible('remaining_visits')
            ->assertSee('Unit / Kamar / Kelas')
            ->assertSee('Sisa Kuota');
    }

    /**
     * Ensure Super Admin can view, filter, and switch business_type in /backoffice with real-time 403 -> 200 -> 403 effect.
     */
    public function test_super_admin_switching_company_business_type_updates_check_in_access_in_real_time(): void
    {
        $this->seed(DatabaseSeeder::class);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $kostOwner = User::query()->where('email', 'kost@test.com')->firstOrFail();
        $kostHarmoni = Company::query()->where('slug', 'kost-harmoni')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();

        /** Step 1: Verify Kost Harmoni starts with 403 Forbidden on check-in routes. */
        $this->actingAs($kostOwner)
            ->get('/app/'.$kostHarmoni->slug.'/membership-check-in-page')
            ->assertForbidden();
        $this->get('/app/'.$kostHarmoni->slug.'/member-check-ins')->assertForbidden();
        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);

        /** Step 2: Super Admin verifies ListCompanies badge/filter, ViewCompany badge, and switches Kost -> Gym. */
        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListCompanies::class)
            ->assertOk()
            ->assertSee('Bidang Usaha')
            ->filterTable('business_type', BusinessType::Kost->value)
            ->assertCanSeeTableRecords([$kostHarmoni])
            ->assertCanNotSeeTableRecords([$gymSehat]);

        Livewire::test(ViewCompany::class, ['record' => $kostHarmoni->getKey()])
            ->assertOk()
            ->assertSee('Kost / Hunian');

        Livewire::test(EditCompany::class, ['record' => $kostHarmoni->getKey()])
            ->fillForm([
                'business_type' => BusinessType::Gym->value,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(BusinessType::Gym, $kostHarmoni->refresh()->business_type);
        $this->flushSession();

        /** Step 3: Verify Kost Harmoni now immediately receives 200 OK on check-in routes. */
        $this->actingAs($kostOwner)
            ->get('/app/'.$kostHarmoni->slug.'/membership-check-in-page')
            ->assertOk();
        $this->get('/app/'.$kostHarmoni->slug.'/member-check-ins')->assertOk();
        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);

        /** Step 4: Super Admin switches Kost Harmoni back from Gym -> Kost. */
        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(EditCompany::class, ['record' => $kostHarmoni->getKey()])
            ->fillForm([
                'business_type' => BusinessType::Kost->value,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(BusinessType::Kost, $kostHarmoni->refresh()->business_type);
        $this->flushSession();

        /** Step 5: Verify Kost Harmoni is immediately blocked again (403 Forbidden) on check-in routes. */
        $this->actingAs($kostOwner)
            ->get('/app/'.$kostHarmoni->slug.'/membership-check-in-page')
            ->assertForbidden();
        $this->get('/app/'.$kostHarmoni->slug.'/member-check-ins')->assertForbidden();

        /** Verify stable URL slugs remain completely unchanged across every Membership resource and page. */
        $this->assertSame('membership-plans', MembershipPlanResource::getSlug());
        $this->assertSame('member-subscriptions', MemberSubscriptionResource::getSlug());
        $this->assertSame('member-check-ins', MemberCheckInResource::getSlug());
        $this->assertSame('membership-check-in-page', MembershipCheckInPage::getSlug());
    }

    /**
     * Flatten Filament navigation groups into [groupLabel => [itemLabel => itemUrl]].
     *
     * @param  array<int, NavigationGroup>  $groups
     * @return array<string, array<string, string>>
     */
    private function extractNavigationMap(array $groups): array
    {
        $map = [];

        foreach ($groups as $group) {
            $groupLabel = $group->getLabel() ?? '__ungrouped__';
            $items = [];

            foreach ($group->getItems() as $item) {
                if (! $item instanceof NavigationItem) {
                    continue;
                }

                $items[$item->getLabel()] = (string) $item->getUrl();
            }

            if ($items !== []) {
                $map[$groupLabel] = $items;
            }
        }

        return $map;
    }
}

