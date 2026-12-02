<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Platform\Filament\Admin\Resources\CompanyResource\Pages\EditCompany;
use Modules\Platform\Filament\Admin\Resources\CompanyResource\Pages\ListCompanies;
use Modules\Platform\Filament\Admin\Resources\CompanyResource\Pages\ViewCompany;
use Modules\Platform\Filament\Admin\Resources\CompanyResource\RelationManagers\CompanyModulesRelationManager;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Web\Filament\Pages\LaundryIntakePage;
use Tests\TestCase;

/**
 * Feature tests verifying Backoffice CompanyResource module & bundle UI and real-time tenant enforcement.
 */
class BackofficeCompanyModuleManagementTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Filament panel and tenant context after each test.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);

        parent::tearDown();
    }

    /**
     * Ensure Super Admin can open ListCompanies, ViewCompany, and EditCompany while regular tenant users are forbidden.
     */
    public function test_super_admin_can_access_company_pages_and_tenant_owner_is_forbidden(): void
    {
        /** Arrange seeded demo users and Toko Maju company. */
        $this->seed(DatabaseSeeder::class);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $tenantOwner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        /** Assert Super Admin receives 200 OK on ListCompanies, ViewCompany, and EditCompany. */
        $this->actingAs($superAdmin)
            ->get('/backoffice/companies')
            ->assertOk();

        $this->actingAs($superAdmin)
            ->get('/backoffice/companies/'.$tokoMaju->getKey())
            ->assertOk();

        $this->actingAs($superAdmin)
            ->get('/backoffice/companies/'.$tokoMaju->getKey().'/edit')
            ->assertOk();

        /** Assert regular tenant owner is blocked with 403 Forbidden across all /backoffice endpoints. */
        $this->actingAs($tenantOwner)
            ->get('/backoffice')
            ->assertForbidden();

        $this->actingAs($tenantOwner)
            ->get('/backoffice/companies')
            ->assertForbidden();

        $this->actingAs($tenantOwner)
            ->get('/backoffice/companies/'.$tokoMaju->getKey())
            ->assertForbidden();
    }

    /**
     * Ensure Atur Modul table action grants laundry access immediately and revoking pos immediately blocks /pos/{slug}.
     */
    public function test_manage_modules_table_action_grants_laundry_and_revokes_pos_in_real_time(): void
    {
        /** Arrange Super Admin, Toko Maju (initially pos + accounting), and module IDs. */
        $this->seed(DatabaseSeeder::class);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $owner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $pos = SaasModule::query()->where('slug', 'pos')->firstOrFail();
        $accounting = SaasModule::query()->where('slug', 'accounting')->firstOrFail();
        $laundry = SaasModule::query()->where('slug', 'laundry')->firstOrFail();

        $this->assertFalse($tokoMaju->hasActiveModule('laundry'));
        $this->assertTrue($tokoMaju->hasActiveModule('pos'));

        /** Act 1: Super Admin uses ListCompanies "Atur Modul" action to add laundry alongside pos and accounting. */
        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListCompanies::class)
            ->assertCanSeeTableRecords([$tokoMaju])
            ->filterTable('active_module', $laundry->getKey())
            ->assertCanNotSeeTableRecords([$tokoMaju])
            ->resetTableFilters()
            ->callTableAction('manageModules', $tokoMaju, data: [
                'module_ids' => [$pos->getKey(), $accounting->getKey(), $laundry->getKey()],
                'is_lifetime' => false,
                'expires_at' => now()->addDays(30)->format('Y-m-d H:i:s'),
                'notes' => 'Aktivasi modul laundry untuk Toko Maju',
            ])
            ->assertHasNoTableActionErrors()
            ->filterTable('active_module', $laundry->getKey())
            ->assertCanSeeTableRecords([$tokoMaju]);

        $this->assertTrue($tokoMaju->hasActiveModule('laundry'));

        /** Verify tenant owner can now open the Laundry module page in /app/toko-maju immediately. */
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);
        $laundryUrl = LaundryIntakePage::getUrl(['tenant' => $tokoMaju]);

        $this->get($laundryUrl)->assertOk();
        $this->get('/pos/'.$tokoMaju->slug)->assertOk();

        /** Act 2: Super Admin revokes POS via "Atur Modul" keeping only accounting and laundry. */
        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);
        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListCompanies::class)
            ->callTableAction('manageModules', $tokoMaju, data: [
                'module_ids' => [$accounting->getKey(), $laundry->getKey()],
                'is_lifetime' => true,
                'notes' => 'Cabut akses POS Toko Maju',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertFalse($tokoMaju->hasActiveModule('pos'));

        /** Verify tenant owner is immediately denied (403 Forbidden) on /pos/toko-maju. */
        $this->actingAs($owner)
            ->get('/pos/'.$tokoMaju->slug)
            ->assertForbidden();
    }

    /**
     * Ensure Terapkan Paket table action applies bundle modules cleanly in merge and replace modes.
     */
    public function test_apply_bundle_table_action_applies_merge_and_replace_modes_accurately(): void
    {
        /** Arrange Super Admin, Kost Harmoni (initially membership + accounting + web), and bundles. */
        $this->seed(DatabaseSeeder::class);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $kostHarmoni = Company::query()->where('slug', 'kost-harmoni')->firstOrFail();

        $retailBundle = SaasBundle::query()->where('slug', 'paket-warung-retail')->firstOrFail();
        $laundryBundle = SaasBundle::query()->where('slug', 'paket-laundry')->firstOrFail();

        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        /** Act 1: Apply Paket Warung & Retail (pos, accounting) in merge mode -> membership and web must remain active. */
        Livewire::test(ListCompanies::class)
            ->callTableAction('applyBundle', $kostHarmoni, data: [
                'bundle_id' => $retailBundle->getKey(),
                'mode' => 'merge',
                'is_lifetime' => false,
                'expires_at' => now()->addDays(30)->format('Y-m-d H:i:s'),
                'notes' => 'Tambah paket retail ke Kost Harmoni',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertTrue($kostHarmoni->hasActiveModule('membership'));
        $this->assertTrue($kostHarmoni->hasActiveModule('web'));
        $this->assertTrue($kostHarmoni->hasActiveModule('pos'));
        $this->assertTrue($kostHarmoni->hasActiveModule('accounting'));

        /** Act 2: Apply Paket Laundry (laundry, pos, accounting, web) in replace mode -> active modules match bundle exactly. */
        Livewire::test(ListCompanies::class)
            ->callTableAction('applyBundle', $kostHarmoni, data: [
                'bundle_id' => $laundryBundle->getKey(),
                'mode' => 'replace',
                'is_lifetime' => true,
                'notes' => 'Ganti ke paket laundry penuh',
            ])
            ->assertHasNoTableActionErrors();

        $expectedModuleIds = collect($laundryBundle->module_ids)->map(static fn (mixed $id): int => (int) $id)->sort()->values()->all();
        $actualModuleIds = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->where('status', 'active')
            ->pluck('module_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->sort()
            ->values()
            ->all();

        $this->assertSame($expectedModuleIds, $actualModuleIds);
        $this->assertFalse($kostHarmoni->hasActiveModule('membership'));
        $this->assertTrue($kostHarmoni->hasActiveModule('laundry'));
    }

    /**
     * Ensure CompanyModulesRelationManager renders owned modules, extends expiry, and revokes single modules.
     */
    public function test_company_modules_relation_manager_updates_expiry_and_revokes_single_module(): void
    {
        /** Arrange Super Admin, Toko Maju, and its POS entitlement row. */
        $this->seed(DatabaseSeeder::class);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $owner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $posModule = SaasModule::query()->where('slug', 'pos')->firstOrFail();

        $posEntitlement = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('module_id', $posModule->getKey())
            ->firstOrFail();

        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        /** Assert ViewCompany and EditCompany pages render header actions cleanly. */
        Livewire::test(ViewCompany::class, ['record' => $tokoMaju->getKey()])
            ->assertActionExists('manageModules')
            ->assertActionExists('applyBundle');

        Livewire::test(EditCompany::class, ['record' => $tokoMaju->getKey()])
            ->assertActionExists('manageModules')
            ->assertActionExists('applyBundle');

        /** Act 1: Render CompanyModulesRelationManager and update POS entitlement to lifetime access. */
        Livewire::test(CompanyModulesRelationManager::class, [
            'ownerRecord' => $tokoMaju,
            'pageClass' => ViewCompany::class,
        ])
            ->assertCanSeeTableRecords([$posEntitlement])
            ->callTableAction('updateAccess', $posEntitlement, data: [
                'is_active' => true,
                'is_lifetime' => true,
                'notes' => 'Perpanjang lifetime via relation manager',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertNull($posEntitlement->fresh()->expires_at);
        $this->assertTrue($tokoMaju->hasActiveModule('pos'));

        /** Act 2: Revoke POS module directly from CompanyModulesRelationManager. */
        Livewire::test(CompanyModulesRelationManager::class, [
            'ownerRecord' => $tokoMaju,
            'pageClass' => ViewCompany::class,
        ])
            ->callTableAction('revokeModule', $posEntitlement)
            ->assertHasNoTableActionErrors();

        $this->assertFalse($tokoMaju->hasActiveModule('pos'));

        /** Verify tenant owner immediately receives 403 Forbidden on /pos/toko-maju. */
        $this->actingAs($owner)
            ->get('/pos/'.$tokoMaju->slug)
            ->assertForbidden();

        /** Act 3: Add Laundry module back using CompanyModulesRelationManager addModule header action. */
        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $laundryModule = SaasModule::query()->where('slug', 'laundry')->firstOrFail();

        Livewire::test(CompanyModulesRelationManager::class, [
            'ownerRecord' => $tokoMaju,
            'pageClass' => ViewCompany::class,
        ])
            ->callTableAction('addModule', data: [
                'module_id' => $laundryModule->getKey(),
                'is_lifetime' => false,
                'expires_at' => now()->addDays(15)->format('Y-m-d H:i:s'),
                'notes' => 'Tambah modul laundry dari relation manager',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertTrue($tokoMaju->hasActiveModule('laundry'));
    }
}
