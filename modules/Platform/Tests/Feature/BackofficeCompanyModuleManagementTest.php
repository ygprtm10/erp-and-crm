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
use Tests\TestCase;

/**
 * Feature tests verifying Backoffice CompanyResource module & Kledo bundle UI and real-time tenant enforcement.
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
     * Ensure Atur Modul table action grants POS access immediately on CV Mandiri Jasa and revoking it blocks /pos/{slug}.
     */
    public function test_manage_modules_table_action_grants_and_revokes_pos_in_real_time(): void
    {
        /** Arrange Super Admin, CV Mandiri Jasa (initially accounting + inventory without pos), and module IDs. */
        $this->seed(DatabaseSeeder::class);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $jasaOwner = User::query()->where('email', 'jasa@test.com')->firstOrFail();
        $cvMandiri = Company::query()->where('slug', 'cv-mandiri-jasa')->firstOrFail();

        $pos = SaasModule::query()->where('slug', 'pos')->firstOrFail();
        $accounting = SaasModule::query()->where('slug', 'accounting')->firstOrFail();
        $inventory = SaasModule::query()->where('slug', 'inventory')->firstOrFail();

        $this->assertFalse($cvMandiri->hasActiveModule('pos'));
        $this->assertTrue($cvMandiri->hasActiveModule('accounting'));
        $this->assertTrue($cvMandiri->hasActiveModule('inventory'));

        /** Act 1: Super Admin uses ListCompanies "Atur Modul" action to add POS to CV Mandiri Jasa. */
        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListCompanies::class)
            ->assertCanSeeTableRecords([$cvMandiri])
            ->filterTable('active_module', $pos->getKey())
            ->assertCanNotSeeTableRecords([$cvMandiri])
            ->resetTableFilters()
            ->callTableAction('manageModules', $cvMandiri, data: [
                'module_ids' => [$accounting->getKey(), $inventory->getKey(), $pos->getKey()],
                'is_lifetime' => false,
                'expires_at' => now()->addDays(30)->format('Y-m-d H:i:s'),
                'notes' => 'Aktivasi modul POS untuk CV Mandiri Jasa',
            ])
            ->assertHasNoTableActionErrors()
            ->filterTable('active_module', $pos->getKey())
            ->assertCanSeeTableRecords([$cvMandiri]);

        $this->assertTrue($cvMandiri->hasActiveModule('pos'));

        /** Verify tenant owner can now open /pos/cv-mandiri-jasa immediately. */
        $this->actingAs($jasaOwner)
            ->get('/pos/'.$cvMandiri->slug)
            ->assertOk();

        /** Act 2: Super Admin revokes POS via "Atur Modul" keeping only accounting and inventory. */
        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);
        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListCompanies::class)
            ->callTableAction('manageModules', $cvMandiri, data: [
                'module_ids' => [$accounting->getKey(), $inventory->getKey()],
                'is_lifetime' => true,
                'notes' => 'Cabut akses POS CV Mandiri Jasa',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertFalse($cvMandiri->hasActiveModule('pos'));

        /** Verify tenant owner is immediately denied (403 Forbidden) on /pos/cv-mandiri-jasa. */
        $this->actingAs($jasaOwner)
            ->get('/pos/'.$cvMandiri->slug)
            ->assertForbidden();
    }

    /**
     * Ensure Terapkan Paket table action applies Kledo Starter, Pro, and Elite bundles cleanly in merge and replace modes.
     */
    public function test_apply_bundle_table_action_applies_merge_and_replace_modes_accurately(): void
    {
        /** Arrange Super Admin, CV Mandiri Jasa (initially Pro: accounting + inventory), and Kledo bundles. */
        $this->seed(DatabaseSeeder::class);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $cvMandiri = Company::query()->where('slug', 'cv-mandiri-jasa')->firstOrFail();

        $eliteBundle = SaasBundle::query()->where('slug', 'elite')->firstOrFail();
        $proBundle = SaasBundle::query()->where('slug', 'pro')->firstOrFail();

        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        /** Act 1: Apply Elite bundle (accounting, inventory, pos) in merge mode -> all 3 modules active. */
        Livewire::test(ListCompanies::class)
            ->callTableAction('applyBundle', $cvMandiri, data: [
                'bundle_id' => $eliteBundle->getKey(),
                'mode' => 'merge',
                'is_lifetime' => false,
                'expires_at' => now()->addDays(30)->format('Y-m-d H:i:s'),
                'notes' => 'Upgrade ke paket Elite',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertTrue($cvMandiri->hasActiveModule('accounting'));
        $this->assertTrue($cvMandiri->hasActiveModule('inventory'));
        $this->assertTrue($cvMandiri->hasActiveModule('pos'));

        /** Act 2: Apply Pro bundle (accounting, inventory) in replace mode -> POS must be revoked. */
        Livewire::test(ListCompanies::class)
            ->callTableAction('applyBundle', $cvMandiri, data: [
                'bundle_id' => $proBundle->getKey(),
                'mode' => 'replace',
                'is_lifetime' => true,
                'notes' => 'Downgrade ke paket Pro',
            ])
            ->assertHasNoTableActionErrors();

        $expectedModuleIds = collect($proBundle->module_ids)->map(static fn (mixed $id): int => (int) $id)->sort()->values()->all();
        $actualModuleIds = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $cvMandiri->getKey())
            ->where('status', 'active')
            ->pluck('module_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->sort()
            ->values()
            ->all();

        $this->assertSame($expectedModuleIds, $actualModuleIds);
        $this->assertFalse($cvMandiri->hasActiveModule('pos'));
        $this->assertTrue($cvMandiri->hasActiveModule('accounting'));
        $this->assertTrue($cvMandiri->hasActiveModule('inventory'));
    }

    /**
     * Ensure CompanyModulesRelationManager renders owned modules, extends expiry, revokes, and re-adds single modules.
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

        /** Act 3: Add POS module back using CompanyModulesRelationManager addModule header action. */
        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(CompanyModulesRelationManager::class, [
            'ownerRecord' => $tokoMaju,
            'pageClass' => ViewCompany::class,
        ])
            ->callTableAction('addModule', data: [
                'module_id' => $posModule->getKey(),
                'is_lifetime' => false,
                'expires_at' => now()->addDays(15)->format('Y-m-d H:i:s'),
                'notes' => 'Aktifkan kembali modul POS dari relation manager',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertTrue($tokoMaju->hasActiveModule('pos'));
    }
}
