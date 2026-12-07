<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransDisplayMode;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Filament\Tenant\Pages\ActiveModulesPage;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasPaymentLog;
use Modules\Platform\Models\SaasSubscription;
use Modules\Platform\Services\PlatformPaymentSettingService;
use Modules\Platform\Services\SaasSubscriptionCheckoutService;
use Tests\TestCase;

/**
 * Verifies the Kledo-style Billing page redesign, strict RBAC, bcmath checkout preview, Direct-to-Channel Snap, Active Sync, and cancellation flows.
 */
class BillingPageRedesignAndCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_SERVER_KEY = 'SB-Mid-server-platform-billing-secret';

    private const PLATFORM_CLIENT_KEY = 'SB-Mid-client-platform-billing-public';

    /**
     * Configure Platform Midtrans credentials via PlatformPaymentSettingService before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        app(PlatformPaymentSettingService::class)->updateSettings([
            'is_enabled' => true,
            'environment' => 'sandbox',
            'merchant_id' => 'PLAT-BILLING-01',
            'client_key' => self::PLATFORM_CLIENT_KEY,
            'server_key' => self::PLATFORM_SERVER_KEY,
            'payment_display_mode' => MidtransDisplayMode::Both->value,
            'default_payment_mode' => MidtransPaymentMode::Snap->value,
            'enabled_core_channels' => MidtransCoreChannel::values(),
        ]);
    }

    /**
     * Clear active Filament tenant context after each test.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Verify Owner accesses the redesigned Indonesian Kledo billing page (200) while non-Owner staff receive 403 Forbidden.
     */
    public function test_rbac_allows_owner_with_indonesian_kledo_tabs_and_forbids_non_owner_staff(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $finance = User::query()->where('email', 'keuangan.rusunawa@test.com')->firstOrFail();
        $warehouse = User::query()->where('email', 'gudang.rusunawa@test.com')->firstOrFail();
        $cashier = User::query()->where('email', 'kasir.rusunawa@test.com')->firstOrFail();

        $billingUrl = ActiveModulesPage::getUrl(['tenant' => $rusunawa], panel: 'app');

        /** Owner sees redesigned Indonesian Kledo Billing UI with zero mixed English headings or raw module slugs. */
        $this->actingAs($owner)
            ->get($billingUrl)
            ->assertOk()
            ->assertSee('Paket Langganan')
            ->assertSee('Modul Add-On')
            ->assertSee('Riwayat Tagihan')
            ->assertSee('Upgrade / Perpanjang Paket')
            ->assertSee('Paket Starter')
            ->assertSee('Paket Pro')
            ->assertSee('Paket Elite')
            ->assertSee('Hemat hingga 17%')
            ->assertDontSee('Subscribed Modules')
            ->assertDontSee('Available Add-On Modules')
            ->assertDontSee('0 modul')
            ->assertDontSee('Paket Kustom')
            ->assertDontSee(self::PLATFORM_SERVER_KEY);

        /** Non-Owner roles must remain strictly blocked with 403 Forbidden. */
        foreach ([$cashier, $warehouse, $finance] as $staffUser) {
            $this->flushSession();
            $this->actingAs($staffUser)
                ->get($billingUrl)
                ->assertForbidden();
        }
    }

    /**
     * Verify bcmath checkout preview computes exact subtotal, yearly discount, savings percentage, and validity period for bundles and add-ons.
     */
    public function test_checkout_preview_calculates_exact_bcmath_pricing_discounts_and_validity_dates(): void
    {
        $this->seed(DatabaseSeeder::class);
        Carbon::setTestNow(Carbon::parse('2026-12-07 09:00:00', 'Asia/Jakarta'));

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $proBundle = SaasBundle::query()->where('slug', 'pro')->firstOrFail();
        $accountingModule = SaasModule::query()->where('slug', 'accounting')->firstOrFail();

        /** Set rusunawa modules to trial so preview starts from now (2026-12-07). */
        CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->update([
                'is_trial' => true,
                'status' => CompanyModuleStatus::Trial->value,
                'expires_at' => now()->addDays(10),
            ]);

        $checkoutService = app(SaasSubscriptionCheckoutService::class);

        /** Preview Pro Monthly: Rp 199.000, zero discount. */
        $proMonthly = $checkoutService->previewCheckout($rusunawa, 'bundle', (int) $proBundle->getKey(), 'monthly');
        $this->assertSame('199000.0000', $proMonthly['subtotal_raw']);
        $this->assertSame('0.0000', $proMonthly['discount_raw']);
        $this->assertSame('199000.0000', $proMonthly['total_raw']);
        $this->assertSame('Rp 199.000', $proMonthly['total_formatted']);
        $this->assertFalse($proMonthly['has_discount']);
        $this->assertSame(0, $proMonthly['savings_percent']);
        $this->assertStringContainsString('07 Des 2026', $proMonthly['effective_period_text']);
        $this->assertStringContainsString('07 Jan 2027', $proMonthly['effective_period_text']);

        /** Preview Pro Yearly: 199000 * 12 = 2388000, annual = 1990000, discount = 398000, savings = 17%. */
        $proYearly = $checkoutService->previewCheckout($rusunawa, 'bundle', (int) $proBundle->getKey(), 'yearly');
        $this->assertSame('2388000.0000', $proYearly['subtotal_raw']);
        $this->assertSame('398000.0000', $proYearly['discount_raw']);
        $this->assertSame('1990000.0000', $proYearly['total_raw']);
        $this->assertSame('Rp 2.388.000', $proYearly['subtotal_formatted']);
        $this->assertSame('Rp 398.000', $proYearly['discount_formatted']);
        $this->assertSame('Rp 1.990.000', $proYearly['total_formatted']);
        $this->assertTrue($proYearly['has_discount']);
        $this->assertSame(17, $proYearly['savings_percent']);
        $this->assertSame('Hemat 17% (Rp 398.000)', $proYearly['savings_badge']);
        $this->assertStringContainsString('07 Des 2027', $proYearly['effective_period_text']);

        /** Preview standalone add-on module (Akuntansi: 149000/mo -> 1788000/yr) and verify renewal extends from active paid expiry. */
        CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->where('module_id', $accountingModule->getKey())
            ->update([
                'is_trial' => false,
                'is_active' => true,
                'status' => CompanyModuleStatus::Active->value,
                'expires_at' => Carbon::parse('2027-01-15 10:00:00', 'Asia/Jakarta'),
            ]);

        $addonYearly = $checkoutService->previewCheckout($rusunawa, 'module', (int) $accountingModule->getKey(), 'yearly');
        $this->assertSame('1788000.0000', $addonYearly['total_raw']);
        $this->assertSame('Rp 1.788.000', $addonYearly['total_formatted']);
        $this->assertStringContainsString('15 Jan 2027', $addonYearly['effective_period_text']);
        $this->assertStringContainsString('15 Jan 2028', $addonYearly['effective_period_text']);

        /** Verify Livewire Mode B Step 1 reactively switches between Monthly and Yearly preview values. */
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        Livewire::test(ActiveModulesPage::class)
            ->call('startBundleCheckout', $proBundle->getKey())
            ->assertSet('viewMode', 'checkout')
            ->assertSet('checkoutStep', 'configure')
            ->assertSee('Preview Rincian Pembayaran')
            ->assertSee('Rp 199.000')
            ->call('setCheckoutBillingCycle', 'yearly')
            ->assertSee('Rp 2.388.000')
            ->assertSee('-Rp 398.000')
            ->assertSee('Rp 1.990.000')
            ->assertDontSee(self::PLATFORM_SERVER_KEY);
    }

    /**
     * Verify Direct-to-Channel Snap checkout sends exact enabled_payments, locks Step 2 state, and never leaks server_key.
     */
    public function test_direct_to_channel_snap_checkout_sends_enabled_payments_enforces_state_lock_and_hides_server_key(): void
    {
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::sequence()
                ->push([
                    'token' => 'snap-direct-bca-001',
                    'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-direct-bca-001',
                ], 201)
                ->push([
                    'token' => 'snap-direct-qris-002',
                    'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-direct-qris-002',
                ], 201),
        ]);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $proBundle = SaasBundle::query()->where('slug', 'pro')->firstOrFail();

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        /** Act 1: Choose Pro Yearly + BCA VA and submit checkout via Mode B. */
        $component = Livewire::test(ActiveModulesPage::class)
            ->call('startBundleCheckout', $proBundle->getKey())
            ->call('setCheckoutBillingCycle', 'yearly')
            ->call('selectPaymentChannel', MidtransCoreChannel::BcaVa->value)
            ->call('submitCheckout')
            ->assertSet('checkoutStep', 'payment')
            ->assertSet('latestCheckout.payment_channel', 'bca_va')
            ->assertSet('latestCheckout.snap_token', 'snap-direct-bca-001')
            ->assertSet('latestCheckout.snap_client_key', self::PLATFORM_CLIENT_KEY)
            ->assertDispatched('open-midtrans-snap', snapToken: 'snap-direct-bca-001')
            ->assertSee('Buka Layar Pembayaran Midtrans')
            ->assertSee('Cek Status Pembayaran')
            ->assertSee('Batalkan & Ganti Metode')
            ->assertDontSee(self::PLATFORM_SERVER_KEY);

        /** Verify State Lock prevents changing cycle or channel while Step 2 is locked. */
        $component
            ->call('setCheckoutBillingCycle', 'monthly')
            ->call('selectPaymentChannel', MidtransCoreChannel::Qris->value)
            ->assertSet('checkoutBillingCycle', 'yearly')
            ->assertSet('selectedPaymentChannel', 'bca_va');

        /** Verify database persisted SUB-* invoice with payment_channel, snap_token, billing_cycle, and payment_expires_at. */
        $bcaInvoice = SaasSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->latest('id')
            ->firstOrFail();

        $this->assertStringStartsWith('SUB-', $bcaInvoice->order_number);
        $this->assertSame('bca_va', $bcaInvoice->payment_channel);
        $this->assertSame('yearly', $bcaInvoice->billing_cycle);
        $this->assertSame('snap-direct-bca-001', $bcaInvoice->midtrans_snap_token);
        $this->assertSame('1990000.0000', $bcaInvoice->amount);
        $this->assertNotNull($bcaInvoice->payment_expires_at);

        /** Act 2: Also verify QRIS channel sends enabled_payments: ['other_qris']. */
        $qrisSub = app(SaasSubscriptionCheckoutService::class)->createDirectSnapCheckout(
            company: $rusunawa,
            itemType: 'bundle',
            itemId: (int) $proBundle->getKey(),
            billingCycle: 'monthly',
            paymentChannel: 'qris',
        );

        $this->assertSame('qris', $qrisSub->payment_channel);
        $this->assertSame('monthly', $qrisSub->billing_cycle);
        $this->assertNotNull($qrisSub->payment_expires_at);

        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
            && $req['transaction_details']['order_id'] === $bcaInvoice->order_number
            && $req['transaction_details']['gross_amount'] === 1990000
            && $req['enabled_payments'] === ['bca_va']
            && ($req['expiry']['unit'] ?? null) === 'minutes');

        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
            && $req['transaction_details']['order_id'] === $qrisSub->order_number
            && $req['enabled_payments'] === ['other_qris']);
    }

    /**
     * Verify Active Sync settles pending SUB-* invoice on Midtrans settlement, converts trial modules to paid, and extends expires_at.
     */
    public function test_active_sync_settles_invoice_converts_trial_to_paid_and_extends_module_expiry(): void
    {
        $this->seed(DatabaseSeeder::class);
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'Asia/Jakarta'));

        $owner = User::factory()->create();
        $trialCompany = Company::factory()->create([
            'name' => 'PT Uji Active Sync',
            'slug' => 'pt-uji-active-sync',
            'trial_ends_at' => now()->addDays(10),
        ]);
        $trialCompany->users()->attach($owner->getKey(), ['is_owner' => true]);

        $accounting = SaasModule::query()->where('slug', 'accounting')->firstOrFail();
        $inventory = SaasModule::query()->where('slug', 'inventory')->firstOrFail();
        $proBundle = SaasBundle::query()->where('slug', 'pro')->firstOrFail();

        foreach ([$accounting, $inventory] as $module) {
            CompanyModule::query()->withoutGlobalScope('company')->create([
                'company_id' => $trialCompany->getKey(),
                'module_id' => $module->getKey(),
                'status' => CompanyModuleStatus::Trial,
                'is_active' => true,
                'is_trial' => true,
                'activated_at' => now()->subDays(4),
                'expires_at' => now()->addDays(10),
            ]);
        }

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-sync-settlement-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-sync-settlement-01',
            ], 201),
            'https://api.sandbox.midtrans.com/v2/SUB-*/status' => Http::response([
                'status_code' => '200',
                'transaction_id' => 'MID-SETTLE-01',
                'gross_amount' => '1990000.00',
                'payment_type' => 'bank_transfer',
                'transaction_status' => 'settlement',
            ], 200),
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($trialCompany, isQuiet: true);

        $component = Livewire::test(ActiveModulesPage::class)
            ->call('startBundleCheckout', $proBundle->getKey())
            ->call('setCheckoutBillingCycle', 'yearly')
            ->call('selectPaymentChannel', MidtransCoreChannel::BcaVa->value)
            ->call('submitCheckout')
            ->assertSet('latestCheckout.status_value', SubscriptionStatus::Pending->value);

        $subscriptionId = (int) $component->get('latestCheckout.subscription_id');

        /** Trigger Active Sync via Cek Status Pembayaran button. */
        $component
            ->call('refreshLatestCheckoutStatus')
            ->assertSet('latestCheckout.status_value', SubscriptionStatus::Paid->value)
            ->assertSee('Pembayaran Berhasil Diverifikasi')
            ->assertSee('Selesai & Kembali ke Paket Aktif');

        $subscription = SaasSubscription::query()->withoutGlobalScope('company')->findOrFail($subscriptionId);
        $this->assertSame(SubscriptionStatus::Paid, $subscription->status);
        $this->assertNotNull($subscription->paid_at);

        /** Verify both Pro modules transitioned from trial to active paid with +12 months expiry. */
        foreach ([$accounting, $inventory] as $module) {
            $entitlement = CompanyModule::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $trialCompany->getKey())
                ->where('module_id', $module->getKey())
                ->firstOrFail();

            $this->assertFalse($entitlement->is_trial);
            $this->assertTrue($entitlement->is_active);
            $this->assertSame(CompanyModuleStatus::Active, $entitlement->status);
            $this->assertTrue($entitlement->expires_at->isSameDay(Carbon::parse('2027-12-07 10:00:00', 'Asia/Jakarta')));
        }

        $this->assertNull($trialCompany->refresh()->trial_ends_at);
    }

    /**
     * Verify Batalkan & Ganti Metode calls Midtrans Cancel API, marks invoice cancelled, and unlocks Step 1 for a fresh method.
     */
    public function test_cancel_and_change_method_calls_midtrans_cancel_api_marks_cancelled_and_allows_new_method(): void
    {
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::sequence()
                ->push([
                    'token' => 'snap-cancel-first-01',
                    'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-cancel-first-01',
                ], 201)
                ->push([
                    'token' => 'snap-cancel-second-02',
                    'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-cancel-second-02',
                ], 201),
            'https://api.sandbox.midtrans.com/v2/SUB-*/cancel' => Http::response([
                'status_code' => '200',
                'transaction_status' => 'cancel',
            ], 200),
        ]);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $eliteBundle = SaasBundle::query()->where('slug', 'elite')->firstOrFail();

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        /** Step 1: Create initial pending invoice with BCA VA. */
        $component = Livewire::test(ActiveModulesPage::class)
            ->call('startBundleCheckout', $eliteBundle->getKey())
            ->call('selectPaymentChannel', MidtransCoreChannel::BcaVa->value)
            ->call('submitCheckout')
            ->assertSet('checkoutStep', 'payment');

        $firstSubId = (int) $component->get('latestCheckout.subscription_id');
        $firstOrderNumber = (string) $component->get('latestCheckout.order_number');

        /** Step 2: Click Batalkan & Ganti Metode -> returns to Step 1 and marks first invoice cancelled. */
        $component
            ->call('cancelActiveCheckout')
            ->assertSet('viewMode', 'checkout')
            ->assertSet('checkoutStep', 'configure')
            ->assertSet('latestCheckout', null);

        $firstSubscription = SaasSubscription::query()->withoutGlobalScope('company')->findOrFail($firstSubId);
        $this->assertSame(SubscriptionStatus::Cancelled, $firstSubscription->status);
        $this->assertNotNull($firstSubscription->cancelled_at);

        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === "https://api.sandbox.midtrans.com/v2/{$firstOrderNumber}/cancel"
            && $req->method() === 'POST');

        $this->assertSame(
            1,
            SaasPaymentLog::query()
                ->where('saas_subscription_id', $firstSubId)
                ->where('event', 'midtrans_subscription_cancelled')
                ->count(),
        );

        /** Step 3: Pick a new payment method (ShopeePay) and generate a clean second invoice. */
        $component
            ->call('selectPaymentChannel', MidtransCoreChannel::ShopeePay->value)
            ->call('submitCheckout')
            ->assertSet('checkoutStep', 'payment')
            ->assertSet('latestCheckout.payment_channel', 'shopeepay')
            ->assertSet('latestCheckout.snap_token', 'snap-cancel-second-02');

        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
            && $req['enabled_payments'] === ['shopeepay']);
    }

    /**
     * Verify pending SUB-* invoices appear in the Riwayat Tagihan tab and can be resumed into Mode B Step 2.
     */
    public function test_pending_invoice_appears_in_billing_history_tab_and_can_be_resumed(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $proBundle = SaasBundle::query()->where('slug', 'pro')->firstOrFail();

        $pendingInvoice = SaasSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $rusunawa->getKey(),
            'bundle_id' => $proBundle->getKey(),
            'order_number' => 'SUB-20261207-RESUME',
            'module_ids' => $proBundle->module_ids,
            'amount' => '199000.0000',
            'duration_months' => 1,
            'billing_cycle' => 'monthly',
            'status' => SubscriptionStatus::Pending,
            'payment_mode' => MidtransPaymentMode::Snap,
            'payment_channel' => MidtransCoreChannel::BniVa->value,
            'midtrans_snap_token' => 'snap-resume-token-01',
            'payment_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-resume-token-01',
            'payment_expires_at' => now()->addMinutes(12),
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        Livewire::test(ActiveModulesPage::class)
            ->assertSee('Bayar Tagihan Tertunda')
            ->call('selectTab', 'history')
            ->assertSee('SUB-20261207-RESUME')
            ->assertSee('Menunggu Bayar')
            ->assertSee('BNI Virtual Account')
            ->assertSee('Lanjutkan Bayar')
            ->call('showSubscriptionPayment', $pendingInvoice->getKey())
            ->assertSet('viewMode', 'checkout')
            ->assertSet('checkoutStep', 'payment')
            ->assertSet('latestCheckout.order_number', 'SUB-20261207-RESUME')
            ->assertSet('latestCheckout.snap_token', 'snap-resume-token-01')
            ->assertSee('Buka Layar Pembayaran Midtrans')
            ->assertSee('Batalkan & Ganti Metode')
            ->assertDontSee(self::PLATFORM_SERVER_KEY);
    }
}
