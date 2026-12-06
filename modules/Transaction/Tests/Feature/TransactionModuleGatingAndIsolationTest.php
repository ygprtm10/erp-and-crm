<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Accounting\Database\Seeders\AccountingDemoSeeder;
use Modules\Core\Database\Seeders\CoreDemoSeeder;
use Modules\Core\Models\Branch;
use Modules\Core\Models\ProductVariant;
use Modules\Platform\Database\Seeders\SaasBundleSeeder;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Database\Seeders\SuperAdminSeeder;
use Modules\Platform\Database\Seeders\TenantDemoSeeder;
use Modules\Transaction\Database\Seeders\TransactionDemoSeeder;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Filament\Pages\PosCashierPage;
use Modules\Transaction\Filament\Resources\OrderResource;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\ListOrders;
use Modules\Transaction\Filament\Resources\PaymentVerificationResource;
use Modules\Transaction\Filament\Resources\PosShiftResource;
use Modules\Transaction\Filament\TransactionPlugin;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Services\OrderCreationService;
use Tests\TestCase;

/**
 * Feature tests verifying TransactionPlugin registration, RequiresModule gating, and cross-tenant isolation.
 */
class TransactionModuleGatingAndIsolationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure OrderResource strictly isolates orders between Toko Maju and CV Mandiri Jasa.
     */
    public function test_order_resource_enforces_cross_tenant_isolation(): void
    {
        /** Arrange seeded Toko Maju and CV Mandiri Jasa orders. */
        $this->seed(DatabaseSeeder::class);

        $appPanel = Filament::getPanel('app');
        $this->assertTrue($appPanel->hasPlugin('transaction'));
        $this->assertSame('transaction', TransactionPlugin::make()->getId());

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $jasaOwner = User::query()->where('email', 'jasa@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $cvMandiri = Company::query()->where('slug', 'cv-mandiri-jasa')->firstOrFail();

        $jasaBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $cvMandiri->getKey())->firstOrFail();
        $jasaVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $cvMandiri->getKey())->where('sku', 'JASA-IT-MTN')->firstOrFail();

        $jasaOrder = app(OrderCreationService::class)->createOrder(
            company: $cvMandiri,
            branch: $jasaBranch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $jasaVariant->getKey(), 'qty' => '1.00']],
            orderNumber: 'TRX-JASA-ISO-01',
        );

        $tokoOrder = Order::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();

        /** Assert Toko Maju sees only its own order and gets 404 when targeting CV Mandiri Jasa order URL. */
        $this->actingAs($owner1);
        Filament::setCurrentPanel($appPanel);
        Filament::setTenant($tokoMaju, isQuiet: true);

        Livewire::test(ListOrders::class)
            ->assertCanSeeTableRecords([$tokoOrder])
            ->assertCanNotSeeTableRecords([$jasaOrder]);

        $this->get('/app/'.$tokoMaju->slug.'/orders/'.$jasaOrder->getKey())->assertNotFound();
        $this->flushSession();

        /** Assert CV Mandiri Jasa sees only its own order and gets 404 when targeting Toko Maju order URL. */
        $this->actingAs($jasaOwner);
        Filament::setTenant($cvMandiri, isQuiet: true);

        Livewire::test(ListOrders::class)
            ->assertCanSeeTableRecords([$jasaOrder])
            ->assertCanNotSeeTableRecords([$tokoOrder]);

        $this->get('/app/'.$cvMandiri->slug.'/orders/'.$tokoOrder->getKey())->assertNotFound();
    }

    /**
     * Ensure RequiresModule enforces pos entitlements on PosShift and PosCashier while keeping OrderResource open for all tenants.
     */
    public function test_requires_module_gating_for_pos_resources(): void
    {
        /** Arrange seeded Toko Maju (pos active) and CV Mandiri Jasa (pos inactive). */
        $this->seed([
            SuperAdminSeeder::class,
            SaasModuleSeeder::class,
            SaasBundleSeeder::class,
            TenantDemoSeeder::class,
            CoreDemoSeeder::class,
            AccountingDemoSeeder::class,
            TransactionDemoSeeder::class,
        ]);

        $appPanel = Filament::getPanel('app');
        $posPanel = Filament::getPanel('pos');
        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $jasaOwner = User::query()->where('email', 'jasa@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $cvMandiri = Company::query()->where('slug', 'cv-mandiri-jasa')->firstOrFail();

        /** Assert Toko Maju accesses Order and PosShift on app panel and PosCashierPage on pos panel. */
        $this->actingAs($owner1);
        Filament::setCurrentPanel($appPanel);
        Filament::setTenant($tokoMaju, isQuiet: true);

        $this->assertTrue(OrderResource::canAccess());
        $this->assertTrue(PosShiftResource::canAccess());

        $this->get(OrderResource::getUrl('index', ['tenant' => $tokoMaju]))->assertOk();
        $this->get(PosShiftResource::getUrl('index', ['tenant' => $tokoMaju]))->assertOk();
        $this->get('/app/'.$tokoMaju->slug.'/pos-cashier')->assertNotFound();

        Filament::setCurrentPanel($posPanel);
        Filament::setTenant($tokoMaju, isQuiet: true);
        $this->assertTrue(PosCashierPage::canAccess());
        $this->get(PosCashierPage::getUrl(panel: 'pos', tenant: $tokoMaju))->assertOk();
        $this->flushSession();

        /** Assert CV Mandiri Jasa accesses OrderResource & PaymentVerificationResource, while PosShift & PosCashierPage return 403. */
        $this->actingAs($jasaOwner);
        Filament::setCurrentPanel($appPanel);
        Filament::setTenant($cvMandiri, isQuiet: true);

        $this->assertTrue(OrderResource::canAccess());
        $this->assertTrue(PaymentVerificationResource::canAccess());
        $this->assertFalse(PosShiftResource::canAccess());

        $this->get(OrderResource::getUrl('index', ['tenant' => $cvMandiri]))->assertOk();
        $this->get(OrderResource::getUrl('create', ['tenant' => $cvMandiri]))->assertOk();
        $this->get(PaymentVerificationResource::getUrl('index', ['tenant' => $cvMandiri]))->assertOk();
        $this->get(PosShiftResource::getUrl('index', ['tenant' => $cvMandiri]))->assertForbidden();

        Filament::setCurrentPanel($posPanel);
        Filament::setTenant($cvMandiri, isQuiet: true);
        $this->assertFalse(PosCashierPage::canAccess());
        $this->get(PosCashierPage::getUrl(panel: 'pos', tenant: $cvMandiri))->assertForbidden();
    }

    /**
     * Ensure /pos/{slug} renders fullscreen workspace without sidebar, enforces 403 gating, and isolates tenants.
     */
    public function test_pos_panel_renders_workspace_without_sidebar_and_enforces_gating_and_cross_tenant_isolation(): void
    {
        /** Arrange seeded tenants: Toko Maju (pos active), Rusunawa Sejahtera (pos active), and CV Mandiri Jasa (no pos). */
        $this->seed(DatabaseSeeder::class);

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $jasaOwner = User::query()->where('email', 'jasa@test.com')->firstOrFail();

        /** Assert Toko Maju renders /pos/toko-maju with fullscreen & admin return controls and no sidebar. */
        $this->actingAs($owner1);
        $this->get('/pos/toko-maju')
            ->assertOk()
            ->assertSee('Layar Penuh')
            ->assertSee('Kembali ke Panel Admin')
            ->assertSee('/app/toko-maju')
            ->assertDontSee('fi-sidebar', false);

        /** Assert cross-tenant access by owner1 to /pos/rusunawa-sejahtera is denied. */
        $crossTenantResponse = $this->get('/pos/rusunawa-sejahtera');
        $this->assertTrue(in_array($crossTenantResponse->getStatusCode(), [403, 404], true));

        $this->flushSession();

        /** Assert CV Mandiri Jasa (without pos module) receives 403 Forbidden on /pos/cv-mandiri-jasa. */
        $this->actingAs($jasaOwner);
        $this->get('/pos/cv-mandiri-jasa')->assertForbidden();
    }

    /**
     * Ensure AppPanelProvider renders the Buka Kasir POS navigation link to /pos/{slug} only when pos module is active.
     */
    public function test_app_panel_navigation_shows_kasir_pos_link_only_for_tenants_with_pos_module(): void
    {
        /** Arrange seeded Toko Maju (with pos) and CV Mandiri Jasa (without pos). */
        $this->seed(DatabaseSeeder::class);

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $jasaOwner = User::query()->where('email', 'jasa@test.com')->firstOrFail();

        /** Assert Toko Maju sees Buka Kasir POS item pointing to /pos/toko-maju in AppPanelProvider sidebar. */
        $this->actingAs($owner1);
        $this->get('/app/toko-maju')
            ->assertOk()
            ->assertSee('Buka Kasir POS')
            ->assertSee('/pos/toko-maju');

        $this->flushSession();

        /** Assert CV Mandiri Jasa does not see Buka Kasir POS item or /pos/cv-mandiri-jasa in AppPanelProvider sidebar. */
        $this->actingAs($jasaOwner);
        $this->get('/app/cv-mandiri-jasa')
            ->assertOk()
            ->assertDontSee('Buka Kasir POS')
            ->assertDontSee('/pos/cv-mandiri-jasa');
    }
}
