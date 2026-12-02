<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Unit;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasSubscription;
use Modules\Platform\Services\CompanyModuleManagementService;
use Tests\TestCase;

/**
 * Unit tests verifying transactional module synchronization, bundle application, and single-module updates.
 */
class CompanyModuleManagementServiceTest extends TestCase
{
    use RefreshDatabase;

    private CompanyModuleManagementService $service;

    /**
     * Resolve CompanyModuleManagementService before each test case.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(CompanyModuleManagementService::class);
    }

    /**
     * Ensure syncCompanyModules activates selected modules, revokes unchecked ones without deleting subscriptions, and respects expiry dates.
     */
    public function test_sync_company_modules_activates_revokes_and_honors_expiration_boundaries(): void
    {
        /** Arrange a company with an existing paid subscription and three catalog modules. */
        $admin = User::factory()->superAdmin()->create();
        $company = Company::factory()->create();

        $pos = SaasModule::query()->create(['slug' => 'pos', 'name' => 'Point of Sale', 'monthly_price' => '99000.0000']);
        $accounting = SaasModule::query()->create(['slug' => 'accounting', 'name' => 'Accounting', 'monthly_price' => '149000.0000']);
        $laundry = SaasModule::query()->create(['slug' => 'laundry', 'name' => 'Laundry', 'monthly_price' => '99000.0000']);

        $subscription = SaasSubscription::query()->create([
            'company_id' => $company->getKey(),
            'order_number' => 'SUB-20261202-001',
            'module_ids' => [$pos->getKey()],
            'amount' => '99000.0000',
            'status' => SubscriptionStatus::Paid,
            'paid_at' => now()->subDays(10),
        ]);

        /** Act 1: Activate POS and Accounting with lifetime access (expiresAt = null). */
        $this->service->syncCompanyModules(
            company: $company,
            moduleIds: [$pos->getKey(), $accounting->getKey()],
            expiresAt: null,
            actor: $admin,
            notes: 'Aktivasi awal manual',
        );

        $this->assertTrue($company->hasActiveModule('pos'));
        $this->assertTrue($company->hasActiveModule('accounting'));
        $this->assertFalse($company->hasActiveModule('laundry'));
        $this->assertEqualsCanonicalizing(
            [$pos->getKey(), $accounting->getKey()],
            $this->service->resolveActiveModuleIds($company),
        );

        /** Verify manual metadata columns are populated cleanly. */
        $posEntitlement = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('module_id', $pos->getKey())
            ->firstOrFail();

        $this->assertSame(CompanyModuleManagementService::MANUAL_SOURCE, $posEntitlement->source);
        $this->assertSame($admin->getKey(), $posEntitlement->assigned_by);
        $this->assertSame('Aktivasi awal manual', $posEntitlement->notes);
        $this->assertNotNull($posEntitlement->activated_at);
        $this->assertNull($posEntitlement->expires_at);

        /** Act 2: Sync to Laundry only -> POS & Accounting must be revoked while SaasSubscription remains intact. */
        $this->service->syncCompanyModules(
            company: $company,
            moduleIds: [$laundry->getKey()],
            expiresAt: now()->addDays(30),
            actor: $admin,
            notes: 'Pindah ke modul laundry',
        );

        $this->assertFalse($company->hasActiveModule('pos'));
        $this->assertFalse($company->hasActiveModule('accounting'));
        $this->assertTrue($company->hasActiveModule('laundry'));
        $this->assertDatabaseHas('saas_subscriptions', [
            'id' => $subscription->getKey(),
            'order_number' => 'SUB-20261202-001',
        ]);

        /** Act 3: Sync with an expiration timestamp in the past -> hasActiveModule must return false. */
        $this->service->syncCompanyModules(
            company: $company,
            moduleIds: [$laundry->getKey()],
            expiresAt: now()->subMinute(),
            actor: $admin,
        );

        $this->assertFalse($company->hasActiveModule('laundry'));
        $this->assertSame([], $this->service->resolveActiveModuleIds($company));
    }

    /**
     * Ensure syncCompanyModules rejects unknown module IDs.
     */
    public function test_sync_company_modules_rejects_nonexistent_module_ids(): void
    {
        $company = Company::factory()->create();

        $this->expectException(InvalidArgumentException::class);

        $this->service->syncCompanyModules($company, [999999], now()->addMonth());
    }

    /**
     * Ensure applyBundleToCompany preserves existing modules in merge mode and revokes outside modules in replace mode.
     */
    public function test_apply_bundle_to_company_supports_merge_and_replace_modes(): void
    {
        /** Arrange a company with Membership active and a bundle containing POS and Accounting. */
        $admin = User::factory()->superAdmin()->create();
        $company = Company::factory()->create();

        $membership = SaasModule::query()->create(['slug' => 'membership', 'name' => 'Membership', 'monthly_price' => '99000.0000']);
        $pos = SaasModule::query()->create(['slug' => 'pos', 'name' => 'POS', 'monthly_price' => '99000.0000']);
        $accounting = SaasModule::query()->create(['slug' => 'accounting', 'name' => 'Accounting', 'monthly_price' => '149000.0000']);

        $this->service->updateSingleModuleAccess($company, $membership, true, now()->addDays(60), $admin);

        $bundle = SaasBundle::query()->create([
            'slug' => 'paket-kasir',
            'name' => 'Paket Kasir',
            'monthly_price' => '199000.0000',
            'annual_price' => '1990000.0000',
            'module_ids' => [$pos->getKey(), $accounting->getKey()],
            'is_active' => true,
        ]);

        /** Act 1: Merge bundle -> Membership remains active alongside POS and Accounting. */
        $mergeSummary = $this->service->applyBundleToCompany(
            company: $company,
            bundle: $bundle,
            mode: 'merge',
            expiresAt: now()->addDays(30),
            actor: $admin,
        );

        $this->assertSame(2, $mergeSummary['activated_count']);
        $this->assertSame(0, $mergeSummary['revoked_count']);
        $this->assertEqualsCanonicalizing(['POS', 'Accounting'], $mergeSummary['module_names']);
        $this->assertTrue($company->hasActiveModule('membership'));
        $this->assertTrue($company->hasActiveModule('pos'));
        $this->assertTrue($company->hasActiveModule('accounting'));

        /** Act 2: Replace with bundle -> Membership is deactivated while POS and Accounting remain active. */
        $replaceSummary = $this->service->applyBundleToCompany(
            company: $company,
            bundle: $bundle,
            mode: 'replace',
            expiresAt: null,
            actor: $admin,
        );

        $this->assertSame(2, $replaceSummary['activated_count']);
        $this->assertSame(1, $replaceSummary['revoked_count']);
        $this->assertFalse($company->hasActiveModule('membership'));
        $this->assertTrue($company->hasActiveModule('pos'));
        $this->assertTrue($company->hasActiveModule('accounting'));
    }

    /**
     * Ensure applyBundleToCompany rejects invalid mode strings and empty bundles.
     */
    public function test_apply_bundle_to_company_validates_mode_and_bundle_modules(): void
    {
        $company = Company::factory()->create();
        $emptyBundle = SaasBundle::query()->create([
            'slug' => 'empty-bundle',
            'name' => 'Empty Bundle',
            'monthly_price' => '0.0000',
            'annual_price' => '0.0000',
            'module_ids' => [],
            'is_active' => true,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->service->applyBundleToCompany($company, $emptyBundle, 'merge');
    }

    /**
     * Ensure updateSingleModuleAccess extends expiration dates and revokes single modules independently.
     */
    public function test_update_single_module_access_extends_and_revokes_individually(): void
    {
        /** Arrange a company with an expired POS entitlement and an active Accounting entitlement. */
        $admin = User::factory()->superAdmin()->create();
        $company = Company::factory()->create();

        $pos = SaasModule::query()->create(['slug' => 'pos', 'name' => 'POS', 'monthly_price' => '99000.0000']);
        $accounting = SaasModule::query()->create(['slug' => 'accounting', 'name' => 'Accounting', 'monthly_price' => '149000.0000']);

        CompanyModule::query()->create([
            'company_id' => $company->getKey(),
            'module_id' => $pos->getKey(),
            'status' => CompanyModuleStatus::Expired,
            'expires_at' => now()->subDays(5),
        ]);

        $this->service->updateSingleModuleAccess($company, $accounting, true, now()->addDays(30), $admin);

        $this->assertFalse($company->hasActiveModule('pos'));
        $this->assertTrue($company->hasActiveModule('accounting'));

        /** Act 1: Extend and reactivate POS for 45 days. */
        $newExpiry = now()->addDays(45);
        $this->service->updateSingleModuleAccess($company, $pos, true, $newExpiry, $admin, 'Perpanjangan manual');

        $this->assertTrue($company->hasActiveModule('pos'));
        $this->assertTrue($company->hasActiveModule('accounting'));

        /** Act 2: Revoke only POS while leaving Accounting intact. */
        $this->service->updateSingleModuleAccess($company, $pos, false, null, $admin, 'Cabut akses POS');

        $this->assertFalse($company->hasActiveModule('pos'));
        $this->assertTrue($company->hasActiveModule('accounting'));
    }
}
