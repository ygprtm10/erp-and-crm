<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Modules\Accounting\Filament\Pages\CashBankPage;
use Modules\Platform\Enums\CompanyRole;
use Modules\Platform\Filament\Tenant\Resources\CompanyStaffResource\Pages\ListCompanyStaff;
use Modules\Platform\Services\CompanyStaffService;
use Tests\TestCase;

/**
 * Verifies Owner staff onboarding, live role updates, safe detachment, anti-lockout protection, and cross-tenant isolation.
 */
class CompanyStaffManagementTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Filament tenant context after each test case.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);

        parent::tearDown();
    }

    /**
     * Verify Owner can add a new staff member, upgrade their role (changing 403 -> 200 live), and detach them without deleting their global User record.
     */
    public function test_owner_can_add_promote_and_detach_staff_and_access_updates_immediately(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $staffService = app(CompanyStaffService::class);

        /** 1. Onboard a brand-new Cashier via ListCompanyStaff modal action. */
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);
        $this->actingAs($owner);

        Livewire::test(ListCompanyStaff::class)
            ->callAction('addStaff', data: [
                'name' => 'Staf Baru Kasir',
                'email' => 'staf.baru@test.com',
                'role' => CompanyRole::Cashier->value,
                'password' => 'secret1234',
            ])
            ->assertHasNoActionErrors();

        $newStaff = User::query()->where('email', 'staf.baru@test.com')->firstOrFail();
        $this->assertTrue(Hash::check('secret1234', $newStaff->password));
        $this->assertSame(CompanyRole::Cashier, $newStaff->roleForCompany($rusunawa));

        /** Duplicate attach in the same company must fail with ValidationException. */
        $duplicateRejected = false;
        try {
            $staffService->addOrAttachStaff($rusunawa, $owner, 'Duplicate', 'staf.baru@test.com', CompanyRole::Cashier);
        } catch (ValidationException) {
            $duplicateRejected = true;
        }
        $this->assertTrue($duplicateRejected);

        /** 2. As Cashier, CashBankPage must return 403 Forbidden. */
        $cashBankUrl = CashBankPage::getUrl(panel: 'app', tenant: $rusunawa);
        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);

        $this->actingAs($newStaff)->get($cashBankUrl)->assertForbidden();

        /** 3. Promote staff from Cashier -> FinanceAdmin: CashBankPage must immediately return 200 OK. */
        $staffService->updateStaffRole($rusunawa, $owner, $newStaff, CompanyRole::FinanceAdmin);
        $this->assertSame(CompanyRole::FinanceAdmin, $newStaff->roleForCompany($rusunawa));

        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);

        $this->actingAs($newStaff)->get($cashBankUrl)->assertOk();

        /** 4. Detach staff from Rusunawa Sejahtera: membership removed while global User remains intact. */
        $staffService->removeStaff($rusunawa, $owner, $newStaff);

        $this->assertNull($newStaff->roleForCompany($rusunawa));
        $this->assertTrue(User::query()->whereKey($newStaff->getKey())->exists());

        /** 5. Attaching an existing global user preserves their existing password untouched. */
        $reattached = $staffService->addOrAttachStaff($rusunawa, $owner, 'Staf Baru', 'staf.baru@test.com', CompanyRole::WarehouseStaff, 'ignored-new-pass');
        $this->assertSame($newStaff->getKey(), $reattached->getKey());
        $this->assertTrue(Hash::check('secret1234', $reattached->fresh()->password));
    }

    /**
     * Verify Anti-Lockout prevents demoting or detaching the sole remaining Owner of a company.
     */
    public function test_anti_lockout_prevents_demoting_or_removing_the_last_remaining_owner(): void
    {
        $this->seed(DatabaseSeeder::class);

        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $soleOwner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $staffService = app(CompanyStaffService::class);

        $this->assertFalse($staffService->canDemoteOrRemove($tokoMaju, $soleOwner));

        $demoteBlocked = false;
        try {
            $staffService->updateStaffRole($tokoMaju, $soleOwner, $soleOwner, CompanyRole::FinanceAdmin);
        } catch (DomainException) {
            $demoteBlocked = true;
        }
        $this->assertTrue($demoteBlocked, 'Sole remaining owner must not be demoted.');

        $removeBlocked = false;
        try {
            $staffService->removeStaff($tokoMaju, $soleOwner, $soleOwner);
        } catch (DomainException) {
            $removeBlocked = true;
        }
        $this->assertTrue($removeBlocked, 'Sole remaining owner must not be removed.');
    }

    /**
     * Verify strict cross-tenant isolation: Toko Maju Owner cannot view, update, or remove Rusunawa Sejahtera staff.
     */
    public function test_cross_tenant_owner_cannot_view_modify_or_remove_another_companys_staff(): void
    {
        $this->seed(DatabaseSeeder::class);

        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $tokoOwner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $rusunawaCashier = User::query()->where('email', 'kasir.rusunawa@test.com')->firstOrFail();

        /** ListCompanyStaff on Toko Maju must NEVER show Rusunawa Sejahtera staff. */
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);
        $this->actingAs($tokoOwner);

        Livewire::test(ListCompanyStaff::class)
            ->assertCanSeeTableRecords([$tokoOwner])
            ->assertCanNotSeeTableRecords([$rusunawaCashier]);

        /** Service-layer calls targeting a user outside Toko Maju must be rejected with DomainException. */
        $staffService = app(CompanyStaffService::class);

        $updateBlocked = false;
        try {
            $staffService->updateStaffRole($tokoMaju, $tokoOwner, $rusunawaCashier, CompanyRole::Owner);
        } catch (DomainException) {
            $updateBlocked = true;
        }
        $this->assertTrue($updateBlocked);

        $removeBlocked = false;
        try {
            $staffService->removeStaff($tokoMaju, $tokoOwner, $rusunawaCashier);
        } catch (DomainException) {
            $removeBlocked = true;
        }
        $this->assertTrue($removeBlocked);
    }
}

