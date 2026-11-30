<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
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
 * Feature tests verifying DB-configured dual-mode (Snap, Core API QRIS, Core API Bank VA) SaaS subscriptions and webhooks.
 */
class DualModeSaasSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private const DB_SERVER_KEY = 'SB-Mid-server-db-priority-sub';

    /**
     * Configure distinct env fallback vs database Midtrans settings before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.midtrans.is_production' => false,
            'services.midtrans.server_key' => 'SB-Mid-server-env-stale',
            'services.midtrans.client_key' => 'SB-Mid-client-env-stale',
        ]);

        app(PlatformPaymentSettingService::class)->updateSettings([
            'is_enabled' => true,
            'environment' => 'sandbox',
            'merchant_id' => 'DB-PLAT-SUB',
            'client_key' => 'SB-Mid-client-db-priority-sub',
            'server_key' => self::DB_SERVER_KEY,
            'payment_display_mode' => MidtransDisplayMode::Both->value,
            'default_payment_mode' => MidtransPaymentMode::Snap->value,
            'enabled_core_channels' => [
                MidtransCoreChannel::Qris->value,
                MidtransCoreChannel::BcaVa->value,
            ],
        ]);
    }

    /**
     * Ensure Snap, Core API QRIS, and Core API BCA VA checkouts use DB server key and activate modules upon webhook settlement.
     */
    public function test_dual_mode_subscriptions_checkout_and_settle_using_database_server_key(): void
    {
        /** Arrange fake Midtrans Snap & Core API charge endpoints, modules, bundle, and company. */
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-db-sub-001',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-db-sub-001',
            ], 201),
            'https://api.sandbox.midtrans.com/v2/charge' => Http::sequence()
                ->push([
                    'status_code' => '201',
                    'transaction_id' => 'QRIS-SUB-001',
                    'qr_string' => '000201010212-SUB-QRIS-001',
                    'expiry_time' => '2026-11-29 10:00:00',
                    'actions' => [
                        ['name' => 'generate-qr-code', 'url' => 'https://api.sandbox.midtrans.com/v2/qris/QRIS-SUB-001/qr-code'],
                    ],
                ], 200)
                ->push([
                    'status_code' => '201',
                    'transaction_id' => 'VA-SUB-001',
                    'expiry_time' => '2026-11-29 10:00:00',
                    'va_numbers' => [
                        ['bank' => 'bca', 'va_number' => '12345000889900'],
                    ],
                ], 200),
        ]);

        $pos = SaasModule::query()->create(['slug' => 'pos', 'name' => 'POS', 'monthly_price' => '99000.0000']);
        $accounting = SaasModule::query()->create(['slug' => 'accounting', 'name' => 'Accounting', 'monthly_price' => '149000.0000']);
        $web = SaasModule::query()->create(['slug' => 'web', 'name' => 'Web', 'monthly_price' => '79000.0000']);

        $bundle = SaasBundle::query()->create([
            'slug' => 'paket-kasir',
            'name' => 'Paket Kasir',
            'monthly_price' => '179000.0000',
            'annual_price' => '1790000.0000',
            'module_ids' => [$pos->getKey()],
            'is_active' => true,
        ]);

        $company = Company::factory()->create();
        $checkout = app(SaasSubscriptionCheckoutService::class);

        /** Act 1: Snap bundle checkout + settlement webhook signed with DB_SERVER_KEY. */
        $snapSub = $checkout->checkoutBundle($company, $bundle, 1, MidtransPaymentMode::Snap);
        $this->assertSame(MidtransPaymentMode::Snap, $snapSub->payment_mode);
        $this->assertSame('snap', $snapSub->payment_channel);
        $this->assertSame('snap-db-sub-001', $snapSub->midtrans_snap_token);

        $this->postJson('/api/v1/platform/webhooks/midtrans', [
            'order_id' => $snapSub->order_number,
            'status_code' => '200',
            'gross_amount' => '179000.00',
            'transaction_status' => 'settlement',
            'signature_key' => hash('sha512', $snapSub->order_number.'200'.'179000.00'.self::DB_SERVER_KEY),
        ])->assertOk()->assertJsonPath('subscription_status', SubscriptionStatus::Paid->value);

        $this->assertTrue($company->refresh()->hasActiveModule('pos'));

        /** Act 2: Core API QRIS module checkout + settlement webhook. */
        $qrisSub = $checkout->checkoutModule($company, $accounting, 1, MidtransPaymentMode::CoreApi, MidtransCoreChannel::Qris);
        $this->assertSame(MidtransPaymentMode::CoreApi, $qrisSub->payment_mode);
        $this->assertSame('qris', $qrisSub->payment_channel);
        $this->assertSame('000201010212-SUB-QRIS-001', $qrisSub->qris_string);
        $this->assertSame('https://api.sandbox.midtrans.com/v2/qris/QRIS-SUB-001/qr-code', $qrisSub->qris_url);
        $this->assertNotNull($qrisSub->payment_expires_at);

        $this->postJson('/api/v1/platform/webhooks/midtrans', [
            'order_id' => $qrisSub->order_number,
            'status_code' => '200',
            'gross_amount' => '149000.00',
            'transaction_status' => 'settlement',
            'payment_type' => 'qris',
            'signature_key' => hash('sha512', $qrisSub->order_number.'200'.'149000.00'.self::DB_SERVER_KEY),
        ])->assertOk();

        $this->assertTrue($company->refresh()->hasActiveModule('accounting'));

        /** Act 3: Core API BCA VA module checkout + settlement webhook. */
        $vaSub = $checkout->checkoutModule($company, $web, 1, MidtransPaymentMode::CoreApi, MidtransCoreChannel::BcaVa);
        $this->assertSame(MidtransPaymentMode::CoreApi, $vaSub->payment_mode);
        $this->assertSame('bca_va', $vaSub->payment_channel);
        $this->assertSame('bca', $vaSub->va_bank);
        $this->assertSame('12345000889900', $vaSub->va_number);
        $this->assertNotNull($vaSub->payment_expires_at);

        /** Verify webhook signed with stale env key is rejected with 403 while DB key succeeds. */
        $this->postJson('/api/v1/platform/webhooks/midtrans', [
            'order_id' => $vaSub->order_number,
            'status_code' => '200',
            'gross_amount' => '79000.00',
            'transaction_status' => 'settlement',
            'signature_key' => hash('sha512', $vaSub->order_number.'200'.'79000.00'.'SB-Mid-server-env-stale'),
        ])->assertForbidden();

        $this->postJson('/api/v1/platform/webhooks/midtrans', [
            'order_id' => $vaSub->order_number,
            'status_code' => '200',
            'gross_amount' => '79000.00',
            'transaction_status' => 'settlement',
            'payment_type' => 'bank_transfer',
            'signature_key' => hash('sha512', $vaSub->order_number.'200'.'79000.00'.self::DB_SERVER_KEY),
        ])->assertOk();

        $this->assertTrue($company->refresh()->hasActiveModule('web'));

        /** Assert HTTP requests used DB_SERVER_KEY rather than env stale key. */
        $expectedAuth = 'Basic '.base64_encode(self::DB_SERVER_KEY.':');
        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->hasHeader('Authorization', $expectedAuth));
    }

    /**
     * Ensure disabled display modes and disabled Core API channels throw DomainException.
     */
    public function test_enforces_allowed_payment_display_mode_and_enabled_core_channels(): void
    {
        $pos = SaasModule::query()->create(['slug' => 'pos', 'name' => 'POS', 'monthly_price' => '99000.0000']);
        $company = Company::factory()->create();
        $checkout = app(SaasSubscriptionCheckoutService::class);

        /** Reject disabled Core API channel (bni_va is not in enabled_core_channels). */
        try {
            $checkout->checkoutModule($company, $pos, 1, MidtransPaymentMode::CoreApi, MidtransCoreChannel::BniVa);
            $this->fail('Expected DomainException for disabled Core API channel.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('not enabled', $exception->getMessage());
        }

        /** Restrict display mode to core_api only and verify Snap is rejected. */
        app(PlatformPaymentSettingService::class)->updateSettings([
            'payment_display_mode' => MidtransDisplayMode::CoreApi->value,
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Snap mode is currently disabled');

        $checkout->checkoutModule($company, $pos, 1, MidtransPaymentMode::Snap);
    }

    /**
     * Ensure ActiveModulesPage checkout supports Snap, Core API QRIS, and Core API BCA VA and displays instructions cleanly.
     */
    public function test_active_modules_page_supports_snap_core_qris_and_core_bca_va_ui_checkouts(): void
    {
        /** Arrange tenant owner, bundle, and fake Midtrans Snap + Core API QRIS & BCA VA endpoints. */
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-ui-dual-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-ui-dual-01',
            ], 201),
            'https://api.sandbox.midtrans.com/v2/charge' => Http::sequence()
                ->push([
                    'status_code' => '201',
                    'transaction_id' => 'QRIS-UI-DUAL-02',
                    'qr_string' => '000201010212-UI-QRIS-DUAL-02',
                    'expiry_time' => '2026-11-29 14:00:00',
                    'actions' => [
                        ['name' => 'generate-qr-code', 'url' => 'https://api.sandbox.midtrans.com/v2/qris/QRIS-UI-DUAL-02/qr-code'],
                    ],
                ], 200)
                ->push([
                    'status_code' => '201',
                    'transaction_id' => 'VA-UI-DUAL-03',
                    'expiry_time' => '2026-11-29 18:00:00',
                    'va_numbers' => [
                        ['bank' => 'bca', 'va_number' => '70012000998877'],
                    ],
                ], 200),
        ]);

        $owner = User::factory()->create();
        $company = Company::factory()->create(['name' => 'PT Dual Mode UI']);
        $company->users()->attach($owner->getKey(), ['is_owner' => true]);

        $pos = SaasModule::query()->create(['slug' => 'pos', 'name' => 'POS', 'monthly_price' => '99000.0000']);
        $bundle = SaasBundle::query()->create([
            'slug' => 'paket-kasir-ui',
            'name' => 'Paket Kasir UI',
            'monthly_price' => '179000.0000',
            'annual_price' => '1790000.0000',
            'module_ids' => [$pos->getKey()],
            'is_active' => true,
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($company, isQuiet: true);

        /** Act 1: Bundle checkout using Snap mode. */
        $component = Livewire::test(ActiveModulesPage::class)
            ->callAction('checkoutBundle', data: [
                'duration_months' => '1',
                'payment_mode' => MidtransPaymentMode::Snap->value,
            ], arguments: [
                'bundleId' => $bundle->getKey(),
            ])
            ->assertHasNoActionErrors()
            ->assertSee('Bayar via Snap Pop-up')
            ->assertSee('https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-ui-dual-01')
            ->assertDontSee(self::DB_SERVER_KEY);

        /** Act 2: Bundle checkout using Core API QRIS mode. */
        $component->callAction('checkoutBundle', data: [
            'duration_months' => '1',
            'payment_mode' => MidtransPaymentMode::CoreApi->value,
            'core_channel' => MidtransCoreChannel::Qris->value,
        ], arguments: [
            'bundleId' => $bundle->getKey(),
        ])
            ->assertHasNoActionErrors()
            ->assertSee('https://api.sandbox.midtrans.com/v2/qris/QRIS-UI-DUAL-02/qr-code')
            ->assertSee('000201010212-UI-QRIS-DUAL-02');

        /** Act 3: Module checkout using Core API BCA VA mode. */
        $component->callAction('checkoutModule', data: [
            'duration_months' => '1',
            'payment_mode' => MidtransPaymentMode::CoreApi->value,
            'core_channel' => MidtransCoreChannel::BcaVa->value,
        ], arguments: [
            'moduleId' => $pos->getKey(),
        ])
            ->assertHasNoActionErrors()
            ->assertSee('BCA Virtual Account')
            ->assertSee('70012000998877');

        /** Verify clicking "Bayar Sekarang / Lihat Instruksi" reloads Snap instruction from history cleanly. */
        $snapSub = SaasSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('payment_mode', MidtransPaymentMode::Snap->value)
            ->firstOrFail();

        $component->call('showSubscriptionPayment', $snapSub->getKey())
            ->assertSet('latestCheckout.order_number', $snapSub->order_number)
            ->assertSee('https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-ui-dual-01');
    }

    /**
     * Ensure SaaS subscription Snap checkout supports Direct-to-Channel selection (QRIS & Mandiri VA) in service and UI.
     */
    public function test_saas_subscription_direct_to_channel_snap_supports_qris_and_mandiri_va(): void
    {
        app(PlatformPaymentSettingService::class)->updateSettings([
            'enabled_core_channels' => [
                MidtransCoreChannel::Qris->value,
                MidtransCoreChannel::MandiriVa->value,
                MidtransCoreChannel::BcaVa->value,
            ],
        ]);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-sub-direct-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-sub-direct-01',
            ], 201),
        ]);

        $owner = User::factory()->create();
        $company = Company::factory()->create(['name' => 'PT Direct Snap Sub']);
        $company->users()->attach($owner->getKey(), ['is_owner' => true]);

        $pos = SaasModule::query()->create(['slug' => 'pos', 'name' => 'POS', 'monthly_price' => '99000.0000']);
        $bundle = SaasBundle::query()->create([
            'slug' => 'paket-kasir-direct',
            'name' => 'Paket Kasir Direct',
            'monthly_price' => '179000.0000',
            'annual_price' => '1790000.0000',
            'module_ids' => [$pos->getKey()],
            'is_active' => true,
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($company, isQuiet: true);

        /** Act 1: ActiveModulesPage checkout using Snap + Mandiri VA channel. */
        Livewire::test(ActiveModulesPage::class)
            ->callAction('checkoutBundle', data: [
                'duration_months' => '1',
                'payment_mode' => MidtransPaymentMode::Snap->value,
                'snap_channel' => MidtransCoreChannel::MandiriVa->value,
            ], arguments: [
                'bundleId' => $bundle->getKey(),
            ])
            ->assertHasNoActionErrors()
            ->assertDispatched('open-midtrans-snap', snapToken: 'snap-sub-direct-01')
            ->assertSet('latestCheckout.payment_channel', 'mandiri_va')
            ->assertDontSee(self::DB_SERVER_KEY);

        /** Act 2: Service checkout using Snap + QRIS channel. */
        $qrisSub = app(SaasSubscriptionCheckoutService::class)->checkoutModule(
            company: $company,
            module: $pos,
            durationMonths: 1,
            paymentMode: MidtransPaymentMode::Snap,
            coreChannel: MidtransCoreChannel::Qris,
        );

        $this->assertSame('qris', $qrisSub->payment_channel);

        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
            && $req['enabled_payments'] === ['echannel']
            && ($req['echannel']['bill_info1'] ?? null) === 'Payment:');

        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
            && $req['enabled_payments'] === ['other_qris']);
    }

    /**
     * Ensure ActiveModulesPage refreshLatestCheckoutStatus actively syncs SUB-* settlement and activates modules idempotently.
     */
    public function test_active_modules_and_webhook_service_sync_subscription_status_from_midtrans(): void
    {
        $owner = User::factory()->create();
        $company = Company::factory()->create(['name' => 'PT Sync Sub']);
        $company->users()->attach($owner->getKey(), ['is_owner' => true]);

        $pos = SaasModule::query()->create([
            'name' => 'POS Sync',
            'slug' => 'pos-sync',
            'monthly_price' => '150000.0000',
            'is_active' => true,
        ]);

        $bundle = SaasBundle::query()->create([
            'name' => 'Paket Sync',
            'slug' => 'paket-sync',
            'monthly_price' => '150000.0000',
            'annual_price' => '1500000.0000',
            'module_ids' => [$pos->getKey()],
            'is_active' => true,
        ]);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-sub-sync-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-sub-sync-01',
            ], 201),
            'https://api.sandbox.midtrans.com/v2/SUB-*/status' => Http::response([
                'status_code' => '200',
                'transaction_id' => 'MID-SUB-SYNC-01',
                'gross_amount' => '150000.00',
                'payment_type' => 'qris',
                'transaction_status' => 'settlement',
            ], 200),
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($company, isQuiet: true);

        $component = Livewire::test(ActiveModulesPage::class)
            ->callAction('checkoutBundle', data: [
                'duration_months' => '1',
                'payment_mode' => MidtransPaymentMode::Snap->value,
                'snap_channel' => MidtransCoreChannel::Qris->value,
            ], arguments: [
                'bundleId' => $bundle->getKey(),
            ])
            ->assertHasNoActionErrors()
            ->assertSet('latestCheckout.status_value', SubscriptionStatus::Pending->value);

        $subscriptionId = (int) $component->get('latestCheckout.subscription_id');
        $subscription = SaasSubscription::query()->withoutGlobalScope('company')->findOrFail($subscriptionId);

        $component
            ->call('refreshLatestCheckoutStatus')
            ->assertSet('latestCheckout.status_value', SubscriptionStatus::Paid->value);

        $this->assertSame(SubscriptionStatus::Paid, $subscription->refresh()->status);
        $this->assertNotNull($subscription->paid_at);

        $companyModule = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('module_id', $pos->getKey())
            ->firstOrFail();

        $this->assertSame(CompanyModuleStatus::Active, $companyModule->status);
        $this->assertSame(
            1,
            SaasPaymentLog::query()
                ->where('saas_subscription_id', $subscription->getKey())
                ->where('event', 'midtrans_sync_settlement')
                ->count(),
        );
    }
}

