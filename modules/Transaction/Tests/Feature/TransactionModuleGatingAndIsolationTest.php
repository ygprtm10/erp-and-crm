<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Core\Models\Branch;
use Modules\Core\Models\ProductVariant;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Database\Seeders\SaasBundleSeeder;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Database\Seeders\SuperAdminSeeder;
use Modules\Platform\Database\Seeders\TenantDemoSeeder;
use Modules\Platform\Models\SaasModule;
use Modules\Accounting\Database\Seeders\AccountingDemoSeeder;
use Modules\Core\Database\Seeders\CoreDemoSeeder;
use Modules\Transaction\Database\Seeders\TransactionDemoSeeder;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Filament\Pages\PosCashierPage;
use Modules\Transaction\Filament\Resources\OrderResource;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\ListOrders;
use Modules\Transaction\Filament\Resources\PaymentVerificationResource;
use Modules\Transaction\Filament\Resources\PosShiftResource;
use Modules\Transaction\Filament\Resources\PosTableResource;
use Modules\Transaction\Filament\Resources\PosTableResource\Pages\CreatePosTable;
use Modules\Transaction\Filament\TransactionPlugin;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\PosTable;
use Modules\Transaction\Services\OrderCreationService;
use Tests\TestCase;

/**
 * Feature tests verifying TransactionPlugin registration, RequiresModule gating, and cross-tenant isolation.
 */
class TransactionModuleGatingAndIsolationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure OrderResource strictly isolates orders between Toko Maju and Gym Sehat.
     */
    public function test_order_resource_enforces_cross_tenant_isolation(): void
    {
        /** Arrange seeded Toko Maju (with TRX-SEED-001) and create an isolated order on Gym Sehat. */
        $this->seed(DatabaseSeeder::class);

        $appPanel = Filament::getPanel('app');
        $this->assertTrue($appPanel->hasPlugin('transaction'));
        $this->assertSame('transaction', TransactionPlugin::make()->getId());

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();

        $gymBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->firstOrFail();
        $gymVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->where('sku', 'GYM-MONTHLY-01')->firstOrFail();

        $gymOrder = app(OrderCreationService::class)->createOrder(
            company: $gymSehat,
            branch: $gymBranch,
            channel: OrderChannel::Membership,
            items: [['product_variant_id' => $gymVariant->getKey(), 'qty' => '1.00']],
            orderNumber: 'TRX-GYM-01',
        );

        $tokoOrder = Order::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();

        /** Assert Toko Maju sees only its own order and gets 404 when targeting Gym Sehat order URL. */
        $this->actingAs($owner1);
        Filament::setCurrentPanel($appPanel);
        Filament::setTenant($tokoMaju, isQuiet: true);

        Livewire::test(ListOrders::class)
            ->assertCanSeeTableRecords([$tokoOrder])
            ->assertCanNotSeeTableRecords([$gymOrder]);

        $this->get('/app/'.$tokoMaju->slug.'/orders/'.$gymOrder->getKey())->assertNotFound();
        $this->flushSession();

        /** Assert Gym Sehat sees only its own order and gets 404 when targeting Toko Maju order URL. */
        $this->actingAs($owner2);
        Filament::setTenant($gymSehat, isQuiet: true);

        Livewire::test(ListOrders::class)
            ->assertCanSeeTableRecords([$gymOrder])
            ->assertCanNotSeeTableRecords([$tokoOrder]);

        $this->get('/app/'.$gymSehat->slug.'/orders/'.$tokoOrder->getKey())->assertNotFound();
    }

    /**
     * Ensure RequiresModule enforces pos and qr_order entitlements on PosShift, PosCashier, and PosTable.
     */
    public function test_requires_module_gating_for_pos_and_qr_order_resources(): void
    {
        /** Arrange seeded Toko Maju (pos active, qr_order inactive) and Gym Sehat (both inactive). */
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
        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();

        /** Assert Toko Maju accesses Order and PosShift on app panel, PosCashierPage on pos panel, while PosTable returns 403. */
        $this->actingAs($owner1);
        Filament::setCurrentPanel($appPanel);
        Filament::setTenant($tokoMaju, isQuiet: true);

        $this->assertTrue(OrderResource::canAccess());
        $this->assertTrue(PosShiftResource::canAccess());
        $this->assertFalse(PosTableResource::canAccess());

        $this->get(OrderResource::getUrl('index', ['tenant' => $tokoMaju]))->assertOk();
        $this->get(PosShiftResource::getUrl('index', ['tenant' => $tokoMaju]))->assertOk();
        $this->get(PosTableResource::getUrl('index', ['tenant' => $tokoMaju]))->assertForbidden();
        $this->get('/app/'.$tokoMaju->slug.'/pos-cashier')->assertNotFound();

        Filament::setCurrentPanel($posPanel);
        Filament::setTenant($tokoMaju, isQuiet: true);
        $this->assertTrue(PosCashierPage::canAccess());
        $this->get(PosCashierPage::getUrl(panel: 'pos', tenant: $tokoMaju))->assertOk();

        /** Activate qr_order module for Toko Maju and verify PosTableResource becomes accessible and creates QR table. */
        Filament::setCurrentPanel($appPanel);
        Filament::setTenant($tokoMaju, isQuiet: true);
        $qrModule = SaasModule::query()->where('slug', 'qr_order')->firstOrFail();
        app(ActivateCompanyModulesAction::class)->execute($tokoMaju, [$qrModule->getKey()]);

        $this->assertTrue(PosTableResource::canAccess());
        $this->get(PosTableResource::getUrl('index', ['tenant' => $tokoMaju]))->assertOk();

        $tokoBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        Livewire::test(CreatePosTable::class)
            ->fillForm([
                'branch_id' => $tokoBranch->getKey(),
                'table_number' => 'T-02',
                'capacity' => 6,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertTrue(PosTable::query()->where('table_number', 'T-02')->exists());
        $this->flushSession();

        /** Assert Gym Sehat accesses OrderResource & PaymentVerificationResource, while PosShift, PosCashierPage, and PosTable return 403. */
        $this->actingAs($owner2);
        Filament::setCurrentPanel($appPanel);
        Filament::setTenant($gymSehat, isQuiet: true);

        $this->assertTrue(OrderResource::canAccess());
        $this->assertTrue(PaymentVerificationResource::canAccess());
        $this->assertFalse(PosShiftResource::canAccess());
        $this->assertFalse(PosTableResource::canAccess());

        $this->get(OrderResource::getUrl('index', ['tenant' => $gymSehat]))->assertOk();
        $this->get(OrderResource::getUrl('create', ['tenant' => $gymSehat]))->assertOk();
        $this->get(PaymentVerificationResource::getUrl('index', ['tenant' => $gymSehat]))->assertOk();
        $this->get(PosShiftResource::getUrl('index', ['tenant' => $gymSehat]))->assertForbidden();
        $this->get(PosTableResource::getUrl('index', ['tenant' => $gymSehat]))->assertForbidden();

        Filament::setCurrentPanel($posPanel);
        Filament::setTenant($gymSehat, isQuiet: true);
        $this->assertFalse(PosCashierPage::canAccess());
        $this->get(PosCashierPage::getUrl(panel: 'pos', tenant: $gymSehat))->assertForbidden();
    }

    /**
     * Ensure /pos/{slug} renders fullscreen workspace without sidebar, enforces 403 gating, and isolates tenants.
     */
    public function test_pos_panel_renders_workspace_without_sidebar_and_enforces_gating_and_cross_tenant_isolation(): void
    {
        /** Arrange seeded tenants: Toko Maju (pos active), Kopi Nusantara (pos active), and Gym Sehat (no pos). */
        $this->seed(DatabaseSeeder::class);

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();

        /** Assert Toko Maju renders /pos/toko-maju with fullscreen & admin return controls and no sidebar. */
        $this->actingAs($owner1);
        $this->get('/pos/toko-maju')
            ->assertOk()
            ->assertSee('Layar Penuh')
            ->assertSee('Kembali ke Panel Admin')
            ->assertSee('/app/toko-maju')
            ->assertDontSee('fi-sidebar', false);

        /** Assert cross-tenant access by owner1 to /pos/kopi-nusantara is denied. */
        $crossTenantResponse = $this->get('/pos/kopi-nusantara');
        $this->assertTrue(in_array($crossTenantResponse->getStatusCode(), [403, 404], true));

        $this->flushSession();

        /** Assert Gym Sehat (without pos module) receives 403 Forbidden on /pos/gym-sehat. */
        $this->actingAs($owner2);
        $this->get('/pos/gym-sehat')->assertForbidden();
    }

    /**
     * Ensure AppPanelProvider renders the Kasir POS navigation link to /pos/{slug} only when pos module is active.
     */
    public function test_app_panel_navigation_shows_kasir_pos_link_only_for_tenants_with_pos_module(): void
    {
        /** Arrange seeded Toko Maju (with pos) and Gym Sehat (without pos). */
        $this->seed(DatabaseSeeder::class);

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();

        /** Assert Toko Maju sees Kasir POS item pointing to /pos/toko-maju in AppPanelProvider sidebar. */
        $this->actingAs($owner1);
        $this->get('/app/toko-maju')
            ->assertOk()
            ->assertSee('Kasir POS')
            ->assertSee('/pos/toko-maju');

        $this->flushSession();

        /** Assert Gym Sehat does not see Kasir POS item or /pos/gym-sehat in AppPanelProvider sidebar. */
        $this->actingAs($owner2);
        $this->get('/app/gym-sehat')
            ->assertOk()
            ->assertDontSee('Kasir POS')
            ->assertDontSee('/pos/gym-sehat');
    }
}
