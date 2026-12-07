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
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransDisplayMode;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\PromoApplicableTarget;
use Modules\Platform\Enums\PromoDiscountType;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Filament\Tenant\Pages\ActiveModulesPage;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasPromoCode;
use Modules\Platform\Models\SaasPromoCodeRedemption;
use Modules\Platform\Models\SaasSubscription;
use Modules\Platform\Services\PlatformPaymentSettingService;
use Modules\Platform\Services\SaasPromoCodeService;
use Tests\TestCase;

/**
 * Verifies bcmath promo code calculations, strict validation rules, ActiveModulesPage checkout integration, Midtrans Snap discounted gross_amount, and quota release on cancellation.
 */
class SaasPromoCodeCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_SERVER_KEY = 'SB-Mid-server-promo-test-secret';

    private const PLATFORM_CLIENT_KEY = 'SB-Mid-client-promo-test-public';

    /**
     * Configure Platform Midtrans credentials before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        app(PlatformPaymentSettingService::class)->updateSettings([
            'is_enabled' => true,
            'environment' => 'sandbox',
            'merchant_id' => 'PLAT-PROMO-01',
            'client_key' => self::PLATFORM_CLIENT_KEY,
            'server_key' => self::PLATFORM_SERVER_KEY,
            'payment_display_mode' => MidtransDisplayMode::Both->value,
            'default_payment_mode' => MidtransPaymentMode::Snap->value,
            'enabled_core_channels' => MidtransCoreChannel::values(),
        ]);
    }

    /**
     * Reset Filament tenant context and test clock after each test.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Verify percentage discount with max cap (HEMAT20), fixed discount (DISKON50K), and all rejection edge cases using strict bcmath.
     */
    public function test_promo_code_validation_and_bcmath_calculation_handles_all_rules_and_edge_cases(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'Asia/Jakarta'));
        $this->seed(DatabaseSeeder::class);

        $company = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $starter = SaasBundle::query()->where('slug', 'starter')->firstOrFail();
        $pro = SaasBundle::query()->where('slug', 'pro')->firstOrFail();
        $accounting = SaasModule::query()->where('slug', 'accounting')->firstOrFail();

        $service = app(SaasPromoCodeService::class);

        /** 1. HEMAT20 on Pro Monthly (199,000 * 20% = 39,800 -> final 159,200). */
        $monthlyResult = $service->validateAndCalculate($company, '  hemat20 ', 'bundle', (int) $pro->getKey(), 'monthly', '199000.0000');
        $this->assertTrue($monthlyResult['valid']);
        $this->assertSame('HEMAT20', $monthlyResult['code']);
        $this->assertSame('39800.0000', $monthlyResult['discount_amount']);
        $this->assertSame('159200.0000', $monthlyResult['final_amount']);

        /** 2. HEMAT20 on Pro Yearly (1,990,000 * 20% = 398,000 -> capped at max_discount_amount 200,000 -> final 1,790,000). */
        $yearlyResult = $service->validateAndCalculate($company, 'HEMAT20', 'bundle', (int) $pro->getKey(), 'yearly', '1990000.0000');
        $this->assertTrue($yearlyResult['valid']);
        $this->assertSame('200000.0000', $yearlyResult['discount_amount']);
        $this->assertSame('1790000.0000', $yearlyResult['final_amount']);

        /** 3. HEMAT20 rejected on Starter bundle (restricted to Pro & Elite) and rejected on standalone module. */
        $starterRejected = $service->validateAndCalculate($company, 'HEMAT20', 'bundle', (int) $starter->getKey(), 'monthly', '99000.0000');
        $this->assertFalse($starterRejected['valid']);
        $this->assertStringContainsString('tidak berlaku', (string) $starterRejected['error']);

        $moduleRejected = $service->validateAndCalculate($company, 'HEMAT20', 'module', (int) $accounting->getKey(), 'monthly', '149000.0000');
        $this->assertFalse($moduleRejected['valid']);

        /** 4. DISKON50K fixed discount succeeds at Rp 199.000 (>= min 150.000) and fails below min_transaction_amount (Rp 99.000). */
        $fixedValid = $service->validateAndCalculate($company, 'DISKON50K', 'bundle', (int) $pro->getKey(), 'monthly', '199000.0000');
        $this->assertTrue($fixedValid['valid']);
        $this->assertSame('50000.0000', $fixedValid['discount_amount']);
        $this->assertSame('149000.0000', $fixedValid['final_amount']);

        $belowMin = $service->validateAndCalculate($company, 'DISKON50K', 'bundle', (int) $starter->getKey(), 'monthly', '99000.0000');
        $this->assertFalse($belowMin['valid']);
        $this->assertStringContainsString('Minimal transaksi', (string) $belowMin['error']);

        /** 5. Invalid / unknown code rejected cleanly. */
        $unknown = $service->validateAndCalculate($company, 'TIDAKADA99', 'bundle', (int) $pro->getKey(), 'monthly', '199000.0000');
        $this->assertFalse($unknown['valid']);

        /** 6. Expired code, cycle-restricted code, exhausted global quota, and Rp 0 Midtrans minimum guard all rejected cleanly. */
        SaasPromoCode::query()->create([
            'code' => 'EXPIRED10',
            'name' => 'Promo Expired',
            'discount_type' => PromoDiscountType::Percentage,
            'discount_value' => '10.0000',
            'ends_at' => now()->subMinute(),
            'is_active' => true,
        ]);
        $this->assertFalse($service->validateAndCalculate($company, 'EXPIRED10', 'bundle', (int) $pro->getKey(), 'monthly', '199000.0000')['valid']);

        SaasPromoCode::query()->create([
            'code' => 'YEARLYONLY',
            'name' => 'Khusus Tahunan',
            'discount_type' => PromoDiscountType::Fixed,
            'discount_value' => '100000.0000',
            'applicable_target' => PromoApplicableTarget::All,
            'applicable_cycles' => ['yearly'],
            'is_active' => true,
        ]);
        $this->assertFalse($service->validateAndCalculate($company, 'YEARLYONLY', 'bundle', (int) $pro->getKey(), 'monthly', '199000.0000')['valid']);
        $this->assertTrue($service->validateAndCalculate($company, 'YEARLYONLY', 'bundle', (int) $pro->getKey(), 'yearly', '1990000.0000')['valid']);

        SaasPromoCode::query()->create([
            'code' => 'QUOTAFULL',
            'name' => 'Kuota Habis',
            'discount_type' => PromoDiscountType::Fixed,
            'discount_value' => '10000.0000',
            'max_total_uses' => 1,
            'used_count' => 1,
            'is_active' => true,
        ]);
        $this->assertFalse($service->validateAndCalculate($company, 'QUOTAFULL', 'bundle', (int) $pro->getKey(), 'monthly', '199000.0000')['valid']);

        SaasPromoCode::query()->create([
            'code' => 'FREE100',
            'name' => 'Gratis 100%',
            'discount_type' => PromoDiscountType::Percentage,
            'discount_value' => '100.0000',
            'is_active' => true,
        ]);
        $tooLow = $service->validateAndCalculate($company, 'FREE100', 'bundle', (int) $pro->getKey(), 'monthly', '199000.0000');
        $this->assertFalse($tooLow['valid']);
        $this->assertStringContainsString('Rp 1.000', (string) $tooLow['error']);
    }

    /**
     * Verify applying HEMAT20 in ActiveModulesPage sends discounted amount to Midtrans Snap, records redemption, enforces per-company limit, and restores quota upon cancellation.
     */
    public function test_applying_promo_code_in_active_modules_checkout_sends_discounted_amount_and_releases_quota_on_cancel(): void
    {
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-promo-hemat20-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-promo-hemat20-01',
            ], 201),
            'https://api.sandbox.midtrans.com/v2/SUB-*/cancel' => Http::response([
                'status_code' => '200',
                'transaction_status' => 'cancel',
            ], 200),
        ]);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $pro = SaasBundle::query()->where('slug', 'pro')->firstOrFail();
        $hemat20 = SaasPromoCode::query()->where('code', 'HEMAT20')->firstOrFail();

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        /** Step 1: Open Pro Yearly checkout (1,990,000), apply HEMAT20 (-200,000 cap -> Rp 1.790.000), and submit. */
        $component = Livewire::test(ActiveModulesPage::class)
            ->call('startBundleCheckout', $pro->getKey())
            ->call('setCheckoutBillingCycle', 'yearly')
            ->set('promoCodeInput', 'hemat20')
            ->call('applyPromoCode')
            ->assertSet('appliedPromoCode', 'HEMAT20')
            ->assertSee('Diskon Kode Promo (HEMAT20)')
            ->assertSee('-Rp 200.000')
            ->assertSee('Rp 1.790.000')
            ->call('selectPaymentChannel', MidtransCoreChannel::BcaVa->value)
            ->call('submitCheckout')
            ->assertSet('checkoutStep', 'payment')
            ->assertSet('latestCheckout.formatted_amount', 'Rp 1.790.000');

        /** Assert Midtrans Snap received exact discounted gross_amount (1790000). */
        $invoiceId = (int) $component->get('latestCheckout.subscription_id');
        $invoice = SaasSubscription::query()->withoutGlobalScope('company')->findOrFail($invoiceId);

        $this->assertSame('1790000.0000', $invoice->amount);
        $this->assertSame('1990000.0000', $invoice->base_amount);
        $this->assertSame('200000.0000', $invoice->promo_code_discount);
        $this->assertSame('HEMAT20', $invoice->promo_code_snapshot);
        $this->assertSame($hemat20->getKey(), $invoice->promo_code_id);

        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
            && $req['transaction_details']['order_id'] === $invoice->order_number
            && $req['transaction_details']['gross_amount'] === 1790000);

        /** Assert promo code quota was incremented and per-company limit blocks a second simultaneous use. */
        $this->assertSame(1, $hemat20->refresh()->used_count);
        $this->assertSame(1, SaasPromoCodeRedemption::query()->where('subscription_invoice_id', $invoice->getKey())->count());

        $secondAttempt = app(SaasPromoCodeService::class)->validateAndCalculate($rusunawa, 'HEMAT20', 'bundle', (int) $pro->getKey(), 'yearly', '1990000.0000');
        $this->assertFalse($secondAttempt['valid']);
        $this->assertStringContainsString('batas pemakaian', (string) $secondAttempt['error']);

        /** Step 2: Cancel pending invoice -> status becomes Cancelled and promo quota is released cleanly. */
        $component->call('cancelActiveCheckout')
            ->assertSet('checkoutStep', 'configure');

        $this->assertSame(SubscriptionStatus::Cancelled, $invoice->refresh()->status);
        $this->assertSame(0, $hemat20->refresh()->used_count);
        $this->assertSame(0, SaasPromoCodeRedemption::query()->where('subscription_invoice_id', $invoice->getKey())->count());

        $reusableAttempt = app(SaasPromoCodeService::class)->validateAndCalculate($rusunawa, 'HEMAT20', 'bundle', (int) $pro->getKey(), 'yearly', '1990000.0000');
        $this->assertTrue($reusableAttempt['valid']);
    }
}
