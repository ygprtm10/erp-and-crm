<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Filament\Tenant\Pages\ActiveModulesPage;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasSubscription;
use Tests\TestCase;

/**
 * Feature tests verifying Platform SaaS subscription webhook API, ActiveModulesPage checkout, and public landing page.
 */
class SaasSubscriptionFlowTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_SERVER_KEY = 'SB-Mid-server-feature-platform';

    /**
     * Configure Platform Midtrans credentials before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.midtrans.is_production' => false,
            'services.midtrans.server_key' => self::PLATFORM_SERVER_KEY,
            'services.midtrans.client_key' => 'SB-Mid-client-feature-platform',
            'services.midtrans.snap_sandbox_url' => 'https://app.sandbox.midtrans.com/snap/v1',
        ]);
    }

    /**
     * Ensure /api/v1/platform/webhooks/midtrans rejects invalid signatures, settles SUB-* orders, and is idempotent.
     */
    public function test_platform_subscription_webhook_endpoint_settles_and_is_idempotent(): void
    {
        /** Arrange seeded catalog and Toko Maju (initially lacks Membership module). */
        $this->seed(DatabaseSeeder::class);

        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $membership = SaasModule::query()->where('slug', 'membership')->firstOrFail();

        $this->assertFalse($tokoMaju->hasActiveModule('membership'));

        $subscription = SaasSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'order_number' => 'SUB-20261128-TKM001',
            'module_ids' => [$membership->getKey()],
            'amount' => '297000.0000',
            'duration_months' => 3,
            'status' => SubscriptionStatus::Pending,
        ]);

        /** Reject forged signature with 403. */
        $this->postJson('/api/v1/platform/webhooks/midtrans', [
            'order_id' => $subscription->order_number,
            'status_code' => '200',
            'gross_amount' => '297000.00',
            'transaction_status' => 'settlement',
            'signature_key' => 'invalid-signature',
        ])->assertForbidden();

        $validPayload = [
            'order_id' => $subscription->order_number,
            'status_code' => '200',
            'gross_amount' => '297000.00',
            'transaction_status' => 'settlement',
            'payment_type' => 'bank_transfer',
            'signature_key' => hash('sha512', $subscription->order_number.'200'.'297000.00'.self::PLATFORM_SERVER_KEY),
        ];

        /** Accept valid settlement webhook and activate Membership for Toko Maju. */
        $this->postJson('/api/v1/platform/webhooks/midtrans', $validPayload)
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('order_number', 'SUB-20261128-TKM001')
            ->assertJsonPath('subscription_status', 'paid');

        $this->assertTrue($tokoMaju->refresh()->hasActiveModule('membership'));

        /** Replay duplicate webhook and confirm idempotent 200 response. */
        $this->postJson('/api/v1/platform/webhooks/midtrans', $validPayload)
            ->assertOk()
            ->assertJsonPath('subscription_status', 'paid');
    }

    /**
     * Ensure ActiveModulesPage checkout actions create SUB-* invoices and isolate history between tenants.
     */
    public function test_active_modules_page_checkout_and_subscription_history_isolation(): void
    {
        /** Arrange seeded tenants and fake Midtrans Snap API response. */
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-token-ui-001',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token-ui-001',
            ], 201),
        ]);

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();

        $paketWarung = SaasBundle::query()->where('slug', 'paket-warung-retail')->firstOrFail();
        $membership = SaasModule::query()->where('slug', 'membership')->firstOrFail();

        /** Create a pre-existing invoice owned strictly by Gym Sehat. */
        SaasSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $gymSehat->getKey(),
            'order_number' => 'SUB-GYM-ISOLATED-01',
            'module_ids' => [$membership->getKey()],
            'amount' => '99000.0000',
            'duration_months' => 1,
            'status' => SubscriptionStatus::Pending,
            'payment_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/gym-only',
        ]);

        /** Act as Toko Maju owner and execute bundle + add-on checkout modals. */
        $this->actingAs($owner1);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        $component = Livewire::test(ActiveModulesPage::class)
            ->assertSee('Paket Warung & Retail')
            ->assertDontSee('SUB-GYM-ISOLATED-01')
            ->callAction('checkoutBundle', data: [
                'duration_months' => '3',
            ], arguments: [
                'bundleId' => $paketWarung->getKey(),
            ])
            ->assertHasNoActionErrors();

        $tokoBundleInvoice = SaasSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->firstOrFail();

        $this->assertStringStartsWith('SUB-', $tokoBundleInvoice->order_number);
        $this->assertSame('597000.0000', $tokoBundleInvoice->amount);
        $component->assertSee($tokoBundleInvoice->order_number);

        $component->callAction('checkoutModule', data: [
            'duration_months' => '1',
        ], arguments: [
            'moduleId' => $membership->getKey(),
        ])->assertHasNoActionErrors();

        $this->assertSame(2, SaasSubscription::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->count());

        $this->flushSession();

        /** Switch to Gym Sehat owner and verify strict isolation of subscription history. */
        $this->actingAs($owner2);
        Filament::setTenant($gymSehat, isQuiet: true);

        Livewire::test(ActiveModulesPage::class)
            ->assertSee('SUB-GYM-ISOLATED-01')
            ->assertDontSee($tokoBundleInvoice->order_number);
    }

    /**
     * Ensure public SaaS landing page at GET / returns 200 and renders dynamic bundles, modules, and portal CTAs.
     */
    public function test_public_landing_page_displays_dynamic_bundles_modules_and_login_ctas(): void
    {
        /** Arrange seeded SaaS catalog. */
        $this->seed(DatabaseSeeder::class);

        /** Act and assert HTTP 200 with dynamic database bundles, modules, and CTA links. */
        $this->get('/')
            ->assertOk()
            ->assertSee('9 Domain Operasional Terpadu')
            ->assertSee('Paket Warung &amp; Retail', false)
            ->assertSee('Paket Kafe &amp; F&amp;B', false)
            ->assertSee('Paket All-in-One')
            ->assertSee('Point of Sale (POS)')
            ->assertSee('Accounting &amp; Double-Entry', false)
            ->assertSee('/app/login')
            ->assertSee('/backoffice/login');
    }
}
