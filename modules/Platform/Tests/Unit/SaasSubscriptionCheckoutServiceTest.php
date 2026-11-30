<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Unit;

use App\Models\Company;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Enums\GatewayOwner;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasPaymentLog;
use Modules\Platform\Models\SaasSubscription;
use Modules\Platform\Services\SaasSubscriptionCheckoutService;
use RuntimeException;
use Tests\TestCase;

/**
 * Unit tests verifying SaaS bundle/module checkout calculations, dependency resolution, and Snap API logging.
 */
class SaasSubscriptionCheckoutServiceTest extends TestCase
{
    use RefreshDatabase;

    private SaasSubscriptionCheckoutService $checkoutService;

    /**
     * Configure fake Platform Midtrans credentials and resolve checkout service before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.midtrans.is_production' => false,
            'services.midtrans.server_key' => 'SB-Mid-server-platform-test',
            'services.midtrans.client_key' => 'SB-Mid-client-platform-test',
            'services.midtrans.snap_sandbox_url' => 'https://app.sandbox.midtrans.com/snap/v1',
        ]);

        $this->checkoutService = app(SaasSubscriptionCheckoutService::class);
    }

    /**
     * Ensure bundle checkout computes multi-month totals with bcmath, persists SUB-* order, and logs Snap payload.
     */
    public function test_checkout_bundle_computes_multi_month_total_and_logs_snap_request(): void
    {
        /** Arrange fake Midtrans Snap API response, modules, bundle, and company. */
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-token-bundle-001',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token-bundle-001',
            ], 201),
        ]);

        $pos = SaasModule::query()->create(['slug' => 'pos', 'name' => 'POS', 'monthly_price' => '99000.0000']);
        $qr = SaasModule::query()->create([
            'slug' => 'qr_order',
            'name' => 'QR Order',
            'monthly_price' => '59000.0000',
            'required_modules' => ['pos'],
        ]);

        $bundle = SaasBundle::query()->create([
            'slug' => 'paket-kasir',
            'name' => 'Paket Kasir',
            'monthly_price' => '179000.0000',
            'annual_price' => '1790000.0000',
            'module_ids' => [$qr->getKey()],
            'is_active' => true,
        ]);

        $company = Company::factory()->create(['name' => 'Toko Uji']);

        /** Act by checking out the bundle for 3 months. */
        $subscription = $this->checkoutService->checkoutBundle($company, $bundle, 3);

        /** Assert SUB-* prefix, 3 x 179000 = 537000.0000, dependency expansion, Snap URL, and payment log. */
        $this->assertStringStartsWith('SUB-', $subscription->order_number);
        $this->assertSame('537000.0000', $subscription->amount);
        $this->assertSame(3, $subscription->duration_months);
        $this->assertSame(SubscriptionStatus::Pending, $subscription->status);
        $this->assertSame('snap-token-bundle-001', $subscription->midtrans_snap_token);
        $this->assertSame('https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token-bundle-001', $subscription->payment_url);
        $this->assertEqualsCanonicalizing([$qr->getKey(), $pos->getKey()], $subscription->module_ids);

        $log = SaasPaymentLog::query()->where('saas_subscription_id', $subscription->getKey())->firstOrFail();
        $this->assertSame(GatewayOwner::Platform, $log->gateway_owner);
        $this->assertSame('snap_checkout_created', $log->event);
        $this->assertSame(201, $log->http_status);

        Http::assertSent(static function (HttpClientRequest $request) use ($subscription): bool {
            return $request->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
                && $request['transaction_details']['order_id'] === $subscription->order_number
                && $request['transaction_details']['gross_amount'] === 537000;
        });

        /** Act again for 12 months and assert discounted annual_price is applied. */
        $annualSubscription = $this->checkoutService->checkoutBundle($company, $bundle, 12);
        $this->assertSame('1790000.0000', $annualSubscription->amount);
    }

    /**
     * Ensure add-on checkout automatically bills missing required_modules unless already active on the company.
     */
    public function test_checkout_module_includes_unowned_dependencies_and_skips_active_dependencies(): void
    {
        /** Arrange fake Snap API, POS + dependent QR Order modules, and company without POS. */
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-token-mod-001',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token-mod-001',
            ], 201),
        ]);

        $pos = SaasModule::query()->create(['slug' => 'pos', 'name' => 'POS', 'monthly_price' => '99000.0000']);
        $qr = SaasModule::query()->create([
            'slug' => 'qr_order',
            'name' => 'QR Order',
            'monthly_price' => '59000.0000',
            'required_modules' => ['pos'],
        ]);

        $company = Company::factory()->create();

        /** Act 1: company lacks POS, so 2 months charges (59000 + 99000) * 2 = 316000.0000. */
        $withDependency = $this->checkoutService->checkoutModule($company, $qr, 2);

        $this->assertSame('316000.0000', $withDependency->amount);
        $this->assertEqualsCanonicalizing([$qr->getKey(), $pos->getKey()], $withDependency->module_ids);

        /** Act 2: activate POS on company, then checkout QR Order for 2 months -> 59000 * 2 = 118000.0000. */
        app(ActivateCompanyModulesAction::class)->execute(
            company: $company,
            moduleIds: [$pos->getKey()],
            expiresAt: now()->addMonth(),
            status: CompanyModuleStatus::Active,
        );

        $onlyQr = $this->checkoutService->checkoutModule($company, $qr, 2);

        $this->assertSame('118000.0000', $onlyQr->amount);
        $this->assertSame([$qr->getKey()], $onlyQr->module_ids);
    }

    /**
     * Ensure invalid duration, inactive bundles, and Snap API errors fail cleanly without orphaned pending rows.
     */
    public function test_checkout_validates_inputs_and_rolls_back_on_snap_failure(): void
    {
        $pos = SaasModule::query()->create(['slug' => 'pos', 'name' => 'POS', 'monthly_price' => '99000.0000']);
        $inactiveBundle = SaasBundle::query()->create([
            'slug' => 'archived-bundle',
            'name' => 'Archived Bundle',
            'monthly_price' => '100000.0000',
            'annual_price' => '1000000.0000',
            'module_ids' => [$pos->getKey()],
            'is_active' => false,
        ]);
        $company = Company::factory()->create();

        /** Invalid duration throws InvalidArgumentException. */
        try {
            $this->checkoutService->checkoutModule($company, $pos, 0);
            $this->fail('Expected InvalidArgumentException for durationMonths=0.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('between 1 and 60', $exception->getMessage());
        }

        /** Inactive bundle throws DomainException. */
        try {
            $this->checkoutService->checkoutBundle($company, $inactiveBundle, 1);
            $this->fail('Expected DomainException for inactive bundle.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('inactive', $exception->getMessage());
        }

        /** Midtrans HTTP 500 rolls back pending subscription record. */
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response(['error' => 'Gateway error'], 500),
        ]);

        $this->expectException(RuntimeException::class);

        try {
            $this->checkoutService->checkoutModule($company, $pos, 1);
        } finally {
            $this->assertSame(0, SaasSubscription::query()->withoutGlobalScope('company')->count());
        }
    }
}

