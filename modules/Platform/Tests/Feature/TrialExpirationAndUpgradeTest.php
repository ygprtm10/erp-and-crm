<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Accounting\Filament\Pages\CashBankPage;
use Modules\Accounting\Filament\Pages\FinancialReportPage;
use Modules\Core\Filament\Resources\ContactResource;
use Modules\Core\Filament\Resources\InventoryStockResource;
use Modules\Core\Filament\Resources\ProductResource;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Platform\Database\Seeders\LocalPlatformMidtransSeeder;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Filament\Tenant\Pages\ActiveModulesPage;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasSubscription;
use Modules\Platform\Services\CompanyModuleManagementService;
use Modules\Platform\Services\CompanyProvisioningService;
use Modules\Platform\Services\PaymentGatewayResolver;
use Modules\Platform\Services\SaasMidtransWebhookService;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Filament\Resources\OrderResource;
use Modules\Transaction\Filament\Resources\PurchaseBillResource;
use Modules\Transaction\Models\Order;
use Tests\TestCase;

/**
 * Feature tests verifying real-time trial expiration gating, saas:expire-trials cleanup, and paid subscription upgrades.
 */
class TrialExpirationAndUpgradeTest extends TestCase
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
     * Ensure real-time trial expiration revokes add-on routes (403) while keeping Starter data accessible (200),
     * saas:expire-trials updates only expired trial rows, and paid upgrade restores access with is_trial = false.
     */
    public function test_trial_expiration_gating_cron_cleanup_and_paid_upgrade_restoration(): void
    {
        /** Arrange fixed clock, seeded modules/platform Midtrans config, trial company, and a paid control company. */
        Carbon::setTestNow(Carbon::parse('2026-12-01 08:00:00'));
        $this->seed([
            SaasModuleSeeder::class,
            LocalPlatformMidtransSeeder::class,
        ]);

        $owner = User::factory()->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $provisioning = app(CompanyProvisioningService::class);
        $moduleService = app(CompanyModuleManagementService::class);

        $trialCompany = $provisioning->provision($owner, ['name' => 'Toko Uji Expired']);
        $paidCompany = Company::factory()->create(['slug' => 'toko-berbayar-kontrol']);
        $accountingModule = SaasModule::query()->where('slug', 'accounting')->firstOrFail();

        $moduleService->updateSingleModuleAccess(
            company: $paidCompany,
            module: $accountingModule,
            isActive: true,
            expiresAt: now()->addMonths(3),
            actor: $superAdmin,
            notes: 'Kontrol berbayar aktif',
        );

        /** Create historical Order during active trial to prove Starter retains full access to prior data after expiry. */
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $trialCompany->getKey())->firstOrFail();
        $customer = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $trialCompany->getKey(),
            'code' => 'CUST-SAFE-001',
            'name' => 'Pelanggan Lama',
            'is_customer' => true,
        ]);
        Order::query()->withoutGlobalScope('company')->create([
            'company_id' => $trialCompany->getKey(),
            'branch_id' => $branch->getKey(),
            'contact_id' => $customer->getKey(),
            'order_number' => 'INV-SAFE-001',
            'channel' => OrderChannel::Invoice,
            'order_status' => OrderStatus::Pending,
            'payment_status' => PaymentStatus::Unpaid,
            'subtotal' => '250000.0000',
            'discount_total' => '0.0000',
            'tax_total' => '0.0000',
            'grand_total' => '250000.0000',
        ]);

        /** 1. Advance clock +15 days -> real-time expiration without running cron yet. */
        Carbon::setTestNow(now()->addDays(15));

        $this->assertFalse($trialCompany->hasActiveModule('accounting'));
        $this->assertFalse($trialCompany->hasActiveModule('inventory'));
        $this->assertFalse($trialCompany->hasActiveModule('pos'));
        $this->assertTrue($trialCompany->hasExpiredTrial());
        $this->assertSame('Trial Habis (Starter)', $trialCompany->subscriptionStatusLabel());

        /** Assert paid add-on routes return 403 Forbidden immediately. */
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($trialCompany, isQuiet: true);

        $this->get(CashBankPage::getUrl(['tenant' => $trialCompany]))->assertForbidden();
        $this->get(FinancialReportPage::getUrl(['tenant' => $trialCompany]))->assertForbidden();
        $this->get(InventoryStockResource::getUrl('index', ['tenant' => $trialCompany]))->assertForbidden();
        $this->get('/pos/'.$trialCompany->slug)->assertForbidden();

        /** Assert core Starter routes and historical data remain 200 OK. */
        $this->get('/app/'.$trialCompany->slug)->assertOk();
        $this->get(OrderResource::getUrl('index', ['tenant' => $trialCompany]))
            ->assertOk()
            ->assertSee('INV-SAFE-001');
        $this->get(PurchaseBillResource::getUrl('index', ['tenant' => $trialCompany]))->assertOk();
        $this->get(ProductResource::getUrl('index', ['tenant' => $trialCompany]))->assertOk();
        $this->get(ContactResource::getUrl('index', ['tenant' => $trialCompany]))->assertOk();
        $this->get(ActiveModulesPage::getUrl(['tenant' => $trialCompany]))->assertOk();

        /** 2. Execute artisan saas:expire-trials and verify only expired trial rows are flagged inactive. */
        $this->artisan('saas:expire-trials')->assertSuccessful();

        $expiredTrialModules = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $trialCompany->getKey())
            ->get();

        $this->assertCount(3, $expiredTrialModules);
        foreach ($expiredTrialModules as $row) {
            $this->assertFalse($row->is_active);
            $this->assertSame(CompanyModuleStatus::Expired, $row->status);
        }

        $paidControlRow = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $paidCompany->getKey())
            ->where('module_id', $accountingModule->getKey())
            ->firstOrFail();

        $this->assertTrue($paidControlRow->is_active);
        $this->assertFalse($paidControlRow->is_trial);
        $this->assertSame(CompanyModuleStatus::Active, $paidControlRow->status);

        /** 3. Simulate paid SUB-... Midtrans settlement webhook upgrading accounting from expired trial to Paid. */
        $subscription = SaasSubscription::query()
            ->withoutGlobalScope('company')
            ->create([
                'company_id' => $trialCompany->getKey(),
                'bundle_id' => null,
                'order_number' => 'SUB-UPGRADE-001',
                'module_ids' => [$accountingModule->getKey()],
                'duration_months' => 1,
                'amount' => '149000.0000',
                'status' => SubscriptionStatus::Pending,
                'payment_mode' => MidtransPaymentMode::Snap,
            ]);

        $credentials = app(PaymentGatewayResolver::class)->resolveForPlatformSubscription();
        $grossAmount = '149000.00';
        $statusCode = '200';
        $signature = hash('sha512', $subscription->order_number.$statusCode.$grossAmount.$credentials->serverKey);

        app(SaasMidtransWebhookService::class)->handle([
            'order_id' => $subscription->order_number,
            'status_code' => $statusCode,
            'gross_amount' => $grossAmount,
            'transaction_status' => 'settlement',
            'signature_key' => $signature,
        ]);

        $upgradedRow = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $trialCompany->getKey())
            ->where('module_id', $accountingModule->getKey())
            ->firstOrFail();

        $this->assertFalse($upgradedRow->is_trial);
        $this->assertTrue($upgradedRow->is_active);
        $this->assertSame(CompanyModuleStatus::Active, $upgradedRow->status);
        $this->assertTrue($trialCompany->hasActiveModule('accounting'));
        $this->assertSame('Berbayar', $trialCompany->subscriptionStatusLabel());

        /** Assert CashBankPage is immediately restored to 200 OK after paid upgrade. */
        $this->get(CashBankPage::getUrl(['tenant' => $trialCompany]))->assertOk();
    }
}

