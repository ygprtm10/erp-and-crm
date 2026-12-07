<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Filament\Admin\Pages\PlatformPaymentSettingsPage;
use Modules\Platform\Filament\Tenant\Pages\ActiveModulesPage;
use Modules\Platform\Models\PlatformPaymentSetting;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasSubscription;
use Modules\Platform\Services\PlatformPaymentConfigService;
use Modules\Platform\Services\SaasSubscriptionCheckoutService;
use Tests\TestCase;

/**
 * Verifies end-to-end single-source-of-truth synchronization between Backoffice PlatformPaymentSettingsPage and Tenant ActiveModulesPage checkout.
 */
class PlatformPaymentSettingsSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SANDBOX_SERVER_KEY = 'SB-Mid-server-sync-secret-999';

    private const SANDBOX_CLIENT_KEY = 'SB-Mid-client-sync-public-999';

    /**
     * Ensure clean config fallback and clear cached Platform payment settings before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.midtrans.is_production' => false,
            'services.midtrans.merchant_id' => null,
            'services.midtrans.client_key' => null,
            'services.midtrans.server_key' => null,
        ]);

        Cache::forget(PlatformPaymentSetting::CACHE_KEY);
        Cache::forget(PlatformPaymentSetting::LEGACY_CACHE_KEY);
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
     * Verify Backoffice configuration, server_key anti-overwrite, array-only caching, and strict sync to ActiveModulesPage checkout.
     */
    public function test_backoffice_settings_sync_channels_expiry_and_readiness_to_tenant_checkout(): void
    {
        $this->seed(DatabaseSeeder::class);
        Carbon::setTestNow(Carbon::parse('2026-12-07 11:00:00', 'Asia/Jakarta'));

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $tenantOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $proBundle = SaasBundle::query()->where('slug', 'pro')->firstOrFail();

        /** 1. Before Backoffice activation: ActiveModulesPage shows gateway not ready and blocks SUB-... checkout. */
        $this->actingAs($tenantOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        Livewire::test(ActiveModulesPage::class)
            ->call('startBundleCheckout', $proBundle->getKey())
            ->assertSet('isPlatformMidtransReady', false)
            ->assertSee('Pembayaran otomatis Midtrans Platform belum siap digunakan.')
            ->call('submitCheckout')
            ->assertSet('checkoutStep', 'configure');

        $this->assertSame(0, SaasSubscription::query()->withoutGlobalScope('company')->count());

        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);

        /** 2. Super Admin opens /backoffice PlatformPaymentSettingsPage (200), activates Sandbox with ['qris', 'bca_va'] and 30m expiry. */
        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->get(PlatformPaymentSettingsPage::getUrl(panel: 'admin'))
            ->assertOk()
            ->assertSee('Midtrans Platform Belum Siap Digunakan')
            ->assertSee('/api/v1/platform/webhooks/midtrans');

        $adminComponent = Livewire::test(PlatformPaymentSettingsPage::class)
            ->fillForm([
                'is_active' => true,
                'is_production' => false,
                'merchant_id' => 'PLAT-SYNC-M01',
                'client_key' => self::SANDBOX_CLIENT_KEY,
                'server_key' => self::SANDBOX_SERVER_KEY,
                'enabled_channels' => ['qris', 'bca_va'],
                'payment_expiry_minutes' => 30,
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Pengaturan Midtrans Platform berhasil disimpan.')
            ->assertSet('data.server_key', null)
            ->assertSet('hasSavedServerKey', true)
            ->assertSee('Midtrans Platform Siap Digunakan (Mode Sandbox)')
            ->assertDontSee(self::SANDBOX_SERVER_KEY);

        /** 3. Anti-overwrite test: re-saving with empty server_key preserves encrypted DB server_key and never exposes it in HTML/Livewire. */
        $adminComponent
            ->fillForm([
                'is_active' => true,
                'is_production' => false,
                'merchant_id' => 'PLAT-SYNC-M02',
                'client_key' => self::SANDBOX_CLIENT_KEY,
                'server_key' => '',
                'enabled_channels' => ['qris', 'bca_va'],
                'payment_expiry_minutes' => 30,
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSet('data.server_key', null)
            ->assertDontSee(self::SANDBOX_SERVER_KEY);

        $rawRow = DB::table('platform_payment_settings')->first();
        $this->assertNotNull($rawRow);
        $this->assertNotSame(self::SANDBOX_SERVER_KEY, $rawRow->server_key);
        $this->assertSame(self::SANDBOX_SERVER_KEY, app(PlatformPaymentConfigService::class)->getServerKey());

        /** Verify cache stores a plain array rather than an Eloquent object (prevents Laravel 13 __PHP_Incomplete_Class). */
        $configService = app(PlatformPaymentConfigService::class);
        $configDto = $configService->getConfig();
        $cachedPayload = Cache::get(PlatformPaymentSetting::CACHE_KEY);
        $this->assertIsArray($cachedPayload);
        $this->assertSame(['qris', 'bca_va'], $configDto->enabledChannels);
        $this->assertSame(30, $configDto->paymentExpiryMinutes);
        $this->assertSame('https://app.sandbox.midtrans.com/snap/snap.js', $configDto->snapJsUrl);
        $this->assertArrayNotHasKey('server_key', $configDto->toArray());

        $this->flushSession();

        /** 4. Switch back to Tenant Owner: ActiveModulesPage is now ready, shows ONLY QRIS & BCA VA, blocks BNI VA, and creates 30-min SUB-*. */
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-sync-bca-30m',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-sync-bca-30m',
            ], 201),
        ]);

        $this->actingAs($tenantOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        $tenantComponent = Livewire::test(ActiveModulesPage::class)
            ->call('startBundleCheckout', $proBundle->getKey())
            ->assertSet('isPlatformMidtransReady', true)
            ->assertDontSee('Pembayaran otomatis Midtrans Platform belum siap digunakan.')
            ->assertSee('QRIS')
            ->assertSee('BCA Virtual Account')
            ->assertDontSee('BNI Virtual Account')
            ->assertDontSee('E-Wallet')
            ->assertDontSee('payment-channel-shopeepay')
            ->assertDontSee(self::SANDBOX_SERVER_KEY);

        /** Attempting to force-select a disabled channel (bni_va) is rejected cleanly by Livewire and backend service. */
        $tenantComponent
            ->call('selectPaymentChannel', MidtransCoreChannel::BniVa->value)
            ->assertNotSet('selectedPaymentChannel', MidtransCoreChannel::BniVa->value);

        try {
            app(SaasSubscriptionCheckoutService::class)->createDirectSnapCheckout(
                company: $rusunawa,
                itemType: 'bundle',
                itemId: (int) $proBundle->getKey(),
                billingCycle: 'monthly',
                paymentChannel: 'bni_va',
            );
            $this->fail('Expected DomainException when forcing a disabled channel bni_va.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('tidak diaktifkan', $exception->getMessage());
        }

        /** Selecting enabled bca_va succeeds and dispatches Snap payload with enabled_payments=['bca_va'] and expiry=30 minutes. */
        $tenantComponent
            ->call('selectPaymentChannel', MidtransCoreChannel::BcaVa->value)
            ->call('submitCheckout')
            ->assertSet('checkoutStep', 'payment')
            ->assertSet('latestCheckout.payment_channel', 'bca_va')
            ->assertSet('latestCheckout.snap_client_key', self::SANDBOX_CLIENT_KEY)
            ->assertDontSee(self::SANDBOX_SERVER_KEY);

        $created = SaasSubscription::query()->withoutGlobalScope('company')->latest('id')->firstOrFail();
        $this->assertStringStartsWith('SUB-', $created->order_number);
        $this->assertNotNull($created->payment_expires_at);
        $this->assertSame('2026-12-07 11:30:00', $created->payment_expires_at->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'));

        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
            && $req['enabled_payments'] === ['bca_va']
            && ($req['expiry']['unit'] ?? null) === 'minutes'
            && ($req['expiry']['duration'] ?? null) === 30
            && $req->hasHeader('Authorization', 'Basic '.base64_encode(self::SANDBOX_SERVER_KEY.':')));
    }

    /**
     * Verify Uji Koneksi Midtrans action treats HTTP 404 as valid authentication and HTTP 401 as invalid, and validates Sandbox/Production key prefixes.
     */
    public function test_connection_probe_and_environment_key_prefix_validation(): void
    {
        $this->seed(DatabaseSeeder::class);
        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/PING-CHECK-CONNECTION/status' => Http::sequence()
                ->push(['status_code' => '404', 'status_message' => "Transaction doesn't exist."], 404)
                ->push(['status_code' => '401', 'status_message' => 'Access denied'], 401),
        ]);

        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        /** Sandbox mode rejects keys missing SB-Mid- prefix. */
        Livewire::test(PlatformPaymentSettingsPage::class)
            ->fillForm([
                'is_active' => true,
                'is_production' => false,
                'client_key' => 'Mid-client-wrong-env',
                'server_key' => 'Mid-server-wrong-env',
                'enabled_channels' => ['qris'],
                'payment_expiry_minutes' => 15,
            ])
            ->call('save')
            ->assertHasFormErrors(['client_key', 'server_key']);

        /** Production mode rejects keys carrying SB-Mid- Sandbox prefix. */
        Livewire::test(PlatformPaymentSettingsPage::class)
            ->fillForm([
                'is_active' => true,
                'is_production' => true,
                'client_key' => self::SANDBOX_CLIENT_KEY,
                'server_key' => self::SANDBOX_SERVER_KEY,
                'enabled_channels' => ['qris'],
                'payment_expiry_minutes' => 15,
            ])
            ->call('save')
            ->assertHasFormErrors(['client_key', 'server_key']);

        /** Save valid Sandbox keys and verify testConnection action interprets 404 as success and 401 as failure. */
        $component = Livewire::test(PlatformPaymentSettingsPage::class)
            ->fillForm([
                'is_active' => true,
                'is_production' => false,
                'client_key' => self::SANDBOX_CLIENT_KEY,
                'server_key' => self::SANDBOX_SERVER_KEY,
                'enabled_channels' => ['qris'],
                'payment_expiry_minutes' => 15,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $component
            ->callAction('testConnection')
            ->assertNotified('Koneksi ke Midtrans Platform (Sandbox) berhasil!');

        $component
            ->callAction('testConnection')
            ->assertNotified('Koneksi Midtrans Platform (Sandbox) Gagal');
    }
}
