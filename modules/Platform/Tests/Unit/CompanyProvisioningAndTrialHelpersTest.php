<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Unit;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Services\DefaultChartOfAccountsProvisioner;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Enums\PaymentGatewayMode;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Services\CompanyModuleManagementService;
use Modules\Platform\Services\CompanyProvisioningService;
use Tests\TestCase;

/**
 * Unit tests covering DefaultChartOfAccountsProvisioner, CompanyProvisioningService edge cases, and Company trial helpers.
 */
class CompanyProvisioningAndTrialHelpersTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Carbon test clock after each test case.
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Ensure CompanyProvisioningService generates unique collision-free slugs, defaults timezone, and validates empty names.
     */
    public function test_provisioning_generates_unique_slugs_and_validates_inputs(): void
    {
        /** Arrange a verified user and seeded SaaS modules. */
        $this->seed(SaasModuleSeeder::class);
        $owner = User::factory()->create();
        $service = app(CompanyProvisioningService::class);

        /** Act by provisioning two identically named companies and checking slug deduplication. */
        $first = $service->provision($owner, [
            'name' => 'Kopi Nusantara',
            'timezone' => 'Invalid/Timezone',
        ]);
        $second = $service->provision($owner, [
            'name' => 'Kopi Nusantara',
            'timezone' => 'Asia/Makassar',
        ]);

        /** Assert unique sequential slugs and safe timezone fallback. */
        $this->assertSame('kopi-nusantara', $first->slug);
        $this->assertSame('kopi-nusantara-2', $second->slug);

        $firstSettings = CompanySetting::query()->withoutGlobalScope('company')->where('company_id', $first->getKey())->firstOrFail();
        $secondSettings = CompanySetting::query()->withoutGlobalScope('company')->where('company_id', $second->getKey())->firstOrFail();

        $this->assertSame('Asia/Jakarta', $firstSettings->timezone);
        $this->assertSame(PaymentGatewayMode::ManualOnly, $firstSettings->payment_gateway_mode);
        $this->assertSame('Asia/Makassar', $secondSettings->timezone);

        /** Assert empty company name is rejected with InvalidArgumentException. */
        $this->expectException(InvalidArgumentException::class);
        $service->provision($owner, ['name' => '   ']);
    }

    /**
     * Ensure Company trial helper methods accurately report Berbayar, Trial (>3d & <=3d), Trial Habis, and Starter states.
     */
    public function test_company_trial_status_helpers_evaluate_all_subscription_states_accurately(): void
    {
        /** Arrange fixed timestamp and seeded modules. */
        Carbon::setTestNow(Carbon::parse('2026-12-01 09:00:00'));
        $this->seed(SaasModuleSeeder::class);

        $owner = User::factory()->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $provisioning = app(CompanyProvisioningService::class);
        $moduleService = app(CompanyModuleManagementService::class);

        /** 1. Starter company with no trial or paid modules. */
        $starterCompany = Company::factory()->create(['trial_ends_at' => null]);
        $this->assertFalse($starterCompany->isOnActiveTrial());
        $this->assertFalse($starterCompany->hasExpiredTrial());
        $this->assertSame(0, $starterCompany->trialDaysRemaining());
        $this->assertSame('Starter', $starterCompany->subscriptionStatusLabel());
        $this->assertSame('gray', $starterCompany->subscriptionStatusColor());

        /** 2. Newly provisioned company on 14-day active trial (> 3 days remaining -> info). */
        $trialCompany = $provisioning->provision($owner, ['name' => 'Usaha Trial Aktif']);
        $this->assertTrue($trialCompany->isOnActiveTrial());
        $this->assertFalse($trialCompany->hasExpiredTrial());
        $this->assertSame(14, $trialCompany->trialDaysRemaining());
        $this->assertSame('Trial (Sisa 14 Hari)', $trialCompany->subscriptionStatusLabel());
        $this->assertSame('info', $trialCompany->subscriptionStatusColor());

        /** 3. Advance 12 days -> 2 days remaining (<= 3 days -> warning). */
        Carbon::setTestNow(Carbon::parse('2026-12-13 09:00:00'));
        $this->assertTrue($trialCompany->isOnActiveTrial());
        $this->assertSame(2, $trialCompany->trialDaysRemaining());
        $this->assertSame('Trial (Sisa 2 Hari)', $trialCompany->subscriptionStatusLabel());
        $this->assertSame('warning', $trialCompany->subscriptionStatusColor());

        /** 4. Advance past 14 days -> expired trial (Starter fallback -> danger). */
        Carbon::setTestNow(Carbon::parse('2026-12-16 09:00:00'));
        $this->assertFalse($trialCompany->isOnActiveTrial());
        $this->assertTrue($trialCompany->hasExpiredTrial());
        $this->assertSame(0, $trialCompany->trialDaysRemaining());
        $this->assertSame('Trial Habis (Starter)', $trialCompany->subscriptionStatusLabel());
        $this->assertSame('danger', $trialCompany->subscriptionStatusColor());

        /** 5. Activate permanent paid module via backoffice -> flips is_trial to false and status to Berbayar. */
        $accountingModule = SaasModule::query()->where('slug', 'accounting')->firstOrFail();
        $moduleService->updateSingleModuleAccess(
            company: $trialCompany,
            module: $accountingModule,
            isActive: true,
            expiresAt: null,
            actor: $superAdmin,
            notes: 'Aktivasi permanen unit test',
        );

        $trialCompany->refresh();
        $entitlement = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $trialCompany->getKey())
            ->where('module_id', $accountingModule->getKey())
            ->firstOrFail();

        $this->assertFalse($entitlement->is_trial);
        $this->assertTrue($entitlement->is_active);
        $this->assertNull($entitlement->expires_at);
        $this->assertTrue($trialCompany->hasActivePaidModule());
        $this->assertFalse($trialCompany->hasExpiredTrial());
        $this->assertSame('Berbayar', $trialCompany->subscriptionStatusLabel());
        $this->assertSame('success', $trialCompany->subscriptionStatusColor());
    }

    /**
     * Ensure extendTrial rejects non-positive durations and never downgrades an already active paid module.
     */
    public function test_extend_trial_validates_days_and_preserves_paid_modules(): void
    {
        /** Arrange a company with one permanent paid module and two expired trial modules. */
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00'));
        $this->seed(SaasModuleSeeder::class);

        $owner = User::factory()->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $provisioning = app(CompanyProvisioningService::class);
        $moduleService = app(CompanyModuleManagementService::class);

        $company = $provisioning->provision($owner, ['name' => 'PT Uji Perpanjangan']);
        $accounting = SaasModule::query()->where('slug', 'accounting')->firstOrFail();
        $moduleService->updateSingleModuleAccess($company, $accounting, true, null, $superAdmin);

        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));
        $provisioning->extendTrial($company, $superAdmin, 7);

        $accountingEntitlement = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('module_id', $accounting->getKey())
            ->firstOrFail();

        $pos = SaasModule::query()->where('slug', 'pos')->firstOrFail();
        $posEntitlement = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('module_id', $pos->getKey())
            ->firstOrFail();

        /** Assert paid accounting module remained non-trial lifetime while pos was reactivated as 7-day trial. */
        $this->assertFalse($accountingEntitlement->is_trial);
        $this->assertNull($accountingEntitlement->expires_at);
        $this->assertTrue($posEntitlement->is_trial);
        $this->assertTrue($posEntitlement->is_active);
        $this->assertSame(CompanyModuleStatus::Trial, $posEntitlement->status);
        $this->assertSame('2026-12-27 10:00:00', $posEntitlement->expires_at?->format('Y-m-d H:i:s'));

        $this->expectException(InvalidArgumentException::class);
        $provisioning->extendTrial($company, $superAdmin, 0);
    }

    /**
     * Ensure DefaultChartOfAccountsProvisioner is strictly idempotent and provisions all required cash/bank and tax accounts.
     */
    public function test_default_coa_provisioner_is_idempotent_and_creates_all_kledo_accounts(): void
    {
        /** Arrange a bare company and run the provisioner twice. */
        $company = Company::factory()->create();
        $provisioner = app(DefaultChartOfAccountsProvisioner::class);

        $provisioner->provisionForCompany($company);
        $provisioner->provisionForCompany($company);

        $accounts = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->get()
            ->keyBy('code');

        /** Assert 20 unique accounts with cash/bank flags set on 1101 and 1102 and required VAT/equity/return accounts present. */
        $this->assertCount(20, $accounts);
        $this->assertTrue($accounts->get('1101')?->is_cash_bank);
        $this->assertTrue($accounts->get('1102')?->is_cash_bank);
        $this->assertTrue($accounts->has('1105'));
        $this->assertTrue($accounts->has('2104'));
        $this->assertTrue($accounts->has('3201'));
        $this->assertTrue($accounts->has('4202'));
        $this->assertTrue($accounts->has('5201'));
    }
}

