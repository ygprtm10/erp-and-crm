<?php

declare(strict_types=1);

namespace Modules\Core\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use DomainException;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Navigation\NavigationManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Filament\Resources\InventoryStockResource;
use Modules\Core\Filament\Resources\ProductResource\Pages\CreateProduct;
use Modules\Core\Filament\Resources\ProductResource\Pages\EditProduct;
use Modules\Core\Filament\Resources\ProductResource\Pages\ListProducts;
use Modules\Core\Models\Branch;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\StockMovement;
use Modules\Platform\Filament\Tenant\Pages\ActiveModulesPage;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Services\CompanyModuleManagementService;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Filament\Pages\PosCashierPage;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Tests\TestCase;

/**
 * Feature tests verifying Inventory module RequiresModule gating, dynamic Super Admin toggling, ProductResource visibility, and graceful transaction/POS fallback.
 */
class InventoryModuleGatingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Filament tenant and panel state after each test.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);
        Filament::setCurrentPanel(Filament::getDefaultPanel());

        parent::tearDown();
    }

    /**
     * Ensure all 3 Kledo demo tenants with active inventory module access Stok & Inventori (200) inside Produk & Inventori.
     */
    public function test_inventory_active_demo_tenants_access_inventory_stocks_and_see_sidebar_menu(): void
    {
        /** Arrange seeded demo tenants (all 3 have inventory active). */
        $this->seed(DatabaseSeeder::class);

        $allowedTenants = [
            ['email' => 'rusunawa@test.com', 'slug' => 'rusunawa-sejahtera'],
            ['email' => 'owner@test.com', 'slug' => 'toko-maju'],
            ['email' => 'jasa@test.com', 'slug' => 'cv-mandiri-jasa'],
        ];

        foreach ($allowedTenants as $tenantInfo) {
            $user = User::query()->where('email', $tenantInfo['email'])->firstOrFail();
            $company = Company::query()->where('slug', $tenantInfo['slug'])->firstOrFail();

            $this->actingAs($user)
                ->get('/app/'.$company->slug)
                ->assertOk();

            $navigation = $this->extractNavigationMap(Filament::getNavigation());

            $this->assertArrayHasKey('Produk & Inventori', $navigation, "Missing Produk & Inventori group for {$company->slug}");
            $this->assertArrayHasKey('Stok & Inventori', $navigation['Produk & Inventori']);
            $this->assertTrue(InventoryStockResource::canAccess());

            $this->get('/app/'.$company->slug.'/inventory-stocks')->assertOk();

            $this->flushSession();
            Filament::setTenant(null, isQuiet: true);
        }
    }

    /**
     * Ensure Starter / zero-module tenants hide Stok & Inventori from sidebar and receive 403 Forbidden on /inventory-stocks.
     */
    public function test_non_inventory_and_unsubscribed_tenants_hide_stock_menu_and_receive_403(): void
    {
        /** Arrange a fresh Starter company with zero add-on modules. */
        $this->seed(DatabaseSeeder::class);

        $starterOwner = User::factory()->create(['is_super_admin' => false]);
        $starterCompany = Company::factory()->create(['slug' => 'tenant-starter']);
        $starterCompany->users()->attach($starterOwner->getKey(), ['is_owner' => true]);

        $this->actingAs($starterOwner)
            ->get('/app/'.$starterCompany->slug)
            ->assertOk();

        $navigation = $this->extractNavigationMap(Filament::getNavigation());

        $this->assertArrayHasKey('Produk & Inventori', $navigation);
        $this->assertArrayNotHasKey('Stok & Inventori', $navigation['Produk & Inventori']);
        $this->assertFalse(InventoryStockResource::canAccess());

        $this->get('/app/'.$starterCompany->slug.'/inventory-stocks')->assertForbidden();
    }

    /**
     * Ensure dynamic activation and revocation via CompanyModuleManagementService immediately toggle 200/403 and ActiveModulesPage lists inventory add-on.
     */
    public function test_dynamic_inventory_module_activation_and_revocation_toggles_access_immediately(): void
    {
        /** Arrange a Starter company without inventory module. */
        $this->seed(DatabaseSeeder::class);

        $starterOwner = User::factory()->create(['is_super_admin' => false]);
        $starterCompany = Company::factory()->create(['slug' => 'starter-dynamic']);
        $starterCompany->users()->attach($starterOwner->getKey(), ['is_owner' => true]);
        $managementService = app(CompanyModuleManagementService::class);

        /** Assert Starter tenant initially gets 403 and sees inventory as an available add-on on ActiveModulesPage. */
        $this->actingAs($starterOwner)
            ->get('/app/'.$starterCompany->slug.'/inventory-stocks')
            ->assertForbidden();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($starterCompany, isQuiet: true);

        $addons = collect(Livewire::test(ActiveModulesPage::class)->get('availableAddOns'));
        $this->assertTrue($addons->contains(static fn (array $addon): bool => $addon['slug'] === 'inventory'));

        /** Act 1: Super Admin activates inventory module via CompanyModuleManagementService. */
        $inventoryModule = SaasModule::query()->where('slug', 'inventory')->firstOrFail();

        $managementService->updateSingleModuleAccess(
            company: $starterCompany,
            module: $inventoryModule,
            isActive: true,
            expiresAt: now()->addMonth(),
        );
        $this->app->forgetInstance(NavigationManager::class);
        Filament::setTenant(null, isQuiet: true);

        $this->actingAs($starterOwner)
            ->get('/app/'.$starterCompany->slug.'/inventory-stocks')
            ->assertOk();

        $navigationAfterGrant = $this->extractNavigationMap(Filament::getNavigation());
        $this->assertArrayHasKey('Stok & Inventori', $navigationAfterGrant['Produk & Inventori'] ?? []);

        /** Act 2: Super Admin revokes inventory module -> immediate 403 Forbidden and Stok & Inventori hidden. */
        $managementService->updateSingleModuleAccess(
            company: $starterCompany,
            module: $inventoryModule,
            isActive: false,
        );
        $this->assertFalse($starterCompany->hasActiveModule('inventory'));
        $this->app->forgetInstance(NavigationManager::class);
        Filament::setTenant(null, isQuiet: true);

        $this->actingAs($starterOwner)
            ->get('/app/'.$starterCompany->slug.'/inventory-stocks')
            ->assertForbidden();

        $this->app->forgetInstance(NavigationManager::class);
        Filament::setTenant(null, isQuiet: true);

        $this->actingAs($starterOwner)
            ->get('/app/'.$starterCompany->slug)
            ->assertOk();

        $navigationAfterRevoke = $this->extractNavigationMap(Filament::getNavigation());
        $this->assertArrayNotHasKey('Stok & Inventori', $navigationAfterRevoke['Produk & Inventori'] ?? []);
    }

    /**
     * Ensure ProductResource hides track_stock controls for non-inventory tenants while retaining full product management.
     */
    public function test_product_resource_hides_track_stock_when_inventory_module_is_inactive(): void
    {
        /** Arrange seeded Toko Maju (inventory active) and CV Mandiri Jasa after revoking inventory. */
        $this->seed(DatabaseSeeder::class);

        $tokoOwner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $tokoProduct = Product::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();

        $jasaOwner = User::query()->where('email', 'jasa@test.com')->firstOrFail();
        $cvMandiri = Company::query()->where('slug', 'cv-mandiri-jasa')->firstOrFail();
        $inventoryModule = SaasModule::query()->where('slug', 'inventory')->firstOrFail();

        app(CompanyModuleManagementService::class)->updateSingleModuleAccess(
            company: $cvMandiri,
            module: $inventoryModule,
            isActive: false,
        );
        $jasaProduct = Product::query()->withoutGlobalScope('company')->where('company_id', $cvMandiri->getKey())->firstOrFail();

        /** Assert Toko Maju sees track_stock in form and table. */
        $this->actingAs($tokoOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        Livewire::test(EditProduct::class, ['record' => $tokoProduct->getKey()])
            ->assertFormFieldIsVisible('track_stock');

        Livewire::test(ListProducts::class)
            ->assertTableColumnVisible('track_stock');

        $this->flushSession();

        /** Assert CV Mandiri Jasa (without inventory) hides track_stock in form and table while still creating products cleanly. */
        $this->actingAs($jasaOwner);
        Filament::setTenant($cvMandiri, isQuiet: true);

        Livewire::test(EditProduct::class, ['record' => $jasaProduct->getKey()])
            ->assertFormFieldIsHidden('track_stock');

        Livewire::test(ListProducts::class)
            ->assertTableColumnHidden('track_stock');

        Livewire::test(CreateProduct::class)
            ->fillForm([
                'name' => 'Audit Sistem Bulanan',
                'slug' => 'audit-sistem-bulanan',
                'type' => ProductType::Service->value,
                'show_on_web' => false,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertTrue(
            Product::query()
                ->where('company_id', $cvMandiri->getKey())
                ->where('slug', 'audit-sistem-bulanan')
                ->exists(),
        );
    }

    /**
     * Ensure POS tenant without inventory checks out zero-stock products smoothly with hidden stock badges and no stock/COGS side effects.
     */
    public function test_pos_tenant_without_inventory_gracefully_checks_out_zero_stock_product_without_stock_badge(): void
    {
        /** Arrange Rusunawa Sejahtera with inventory revoked (pos + accounting active, inventory INACTIVE). */
        $this->seed(DatabaseSeeder::class);

        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $inventoryModule = SaasModule::query()->where('slug', 'inventory')->firstOrFail();

        app(CompanyModuleManagementService::class)->updateSingleModuleAccess(
            company: $rusunawa,
            module: $inventoryModule,
            isActive: false,
        );

        $this->assertTrue($rusunawa->hasActiveModule('pos'));
        $this->assertFalse($rusunawa->hasActiveModule('inventory'));

        $existingMovementsCount = StockMovement::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->count();

        $detergentProduct = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $rusunawa->getKey(),
            'name' => 'Deterjen Sachet Warung',
            'slug' => 'deterjen-sachet-warung',
            'type' => ProductType::Goods,
            'track_stock' => true,
            'show_on_web' => false,
        ]);

        $detergentVariant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $rusunawa->getKey(),
            'product_id' => $detergentProduct->getKey(),
            'name' => 'Sachet 100ml',
            'sku' => 'RSN-DET-100',
            'unit' => ProductUnit::Pcs,
            'cost_price' => '10000.0000',
            'selling_price' => '25000.0000',
            'is_active' => true,
        ]);

        $this->actingAs($rusunawaOwner);
        Filament::setCurrentPanel(Filament::getPanel('pos'));
        Filament::setTenant($rusunawa, isQuiet: true);

        /** Act 1: Mount PosCashierPage and verify stock badge is hidden and zero-stock item is NOT disabled. */
        $component = Livewire::test(PosCashierPage::class)
            ->assertOk()
            ->assertSet('has_inventory_module', false)
            ->assertSee('Deterjen Sachet Warung')
            ->assertDontSee('0 pcs')
            ->assertDontSee('Jasa / Non-Stok');

        $catalogItem = collect($component->get('catalogItems'))->firstWhere('variant_id', $detergentVariant->getKey());
        $this->assertIsArray($catalogItem);
        $this->assertFalse($catalogItem['is_out_of_stock']);
        $this->assertSame('', $catalogItem['stock_label']);

        /** Act 2: Add to cart, increment to 2 pcs, and complete Cash checkout to Paid without stock errors. */
        $component
            ->call('addToCart', $detergentVariant->getKey())
            ->call('incrementCartItem', $detergentVariant->getKey());

        $cartSummary = $component->get('cartSummary');
        $this->assertTrue($cartSummary['items'][0]['can_increment']);
        $this->assertSame('2.00', $cartSummary['items'][0]['qty']);

        $component
            ->set('paymentMethod', PaymentMethod::Cash->value)
            ->call('checkout')
            ->assertSet('cart', []);

        $paidOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(PaymentStatus::Paid, $paidOrder->payment_status);
        $this->assertSame('50000.0000', $paidOrder->grand_total);

        /** Assert zero new stock movements created and Revenue journal omits COGS (5101) / Inventory (1201). */
        $this->assertSame(
            $existingMovementsCount,
            StockMovement::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->count(),
        );

        $journal = Journal::query()
            ->withoutGlobalScope('company')
            ->with('items')
            ->where('company_id', $rusunawa->getKey())
            ->where('reference_type', Order::class)
            ->where('reference_id', $paidOrder->getKey())
            ->firstOrFail();

        $accountsByCode = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->get()
            ->keyBy('code');

        $itemsByAccount = $journal->items->keyBy('account_id');
        $this->assertSame('50000.0000', $itemsByAccount->get($accountsByCode->get('1101')->getKey())->debit);
        $this->assertSame('50000.0000', $itemsByAccount->get($accountsByCode->get('4101')->getKey())->credit);
        $this->assertFalse($itemsByAccount->has($accountsByCode->get('5101')->getKey()));
        $this->assertFalse($itemsByAccount->has($accountsByCode->get('1201')->getKey()));
    }

    /**
     * Ensure POS tenant with active inventory (Toko Maju) still enforces zero-stock validation and deducts stock precisely via bcmath.
     */
    public function test_pos_tenant_with_inventory_enforces_stock_validation_and_deducts_stock_with_bcmath(): void
    {
        /** Arrange seeded Toko Maju (pos + inventory + accounting active). */
        $this->seed(DatabaseSeeder::class);

        $owner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $kopiVariant = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('sku', 'KOPI-ARB-250')
            ->firstOrFail();

        $emptyProduct = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'name' => 'Gula Aren Habis',
            'slug' => 'gula-aren-habis',
            'type' => ProductType::Goods,
            'track_stock' => true,
            'show_on_web' => false,
        ]);

        $emptyVariant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'product_id' => $emptyProduct->getKey(),
            'name' => '500g',
            'sku' => 'GULA-ZERO-500',
            'unit' => ProductUnit::Pcs,
            'cost_price' => '15000.0000',
            'selling_price' => '25000.0000',
            'is_active' => true,
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('pos'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        /** Assert PosCashierPage shows stock badges and marks zero-stock item out-of-stock. */
        $component = Livewire::test(PosCashierPage::class)
            ->assertOk()
            ->assertSet('has_inventory_module', true)
            ->assertSee('50 pcs')
            ->assertSee('0 pcs');

        $emptyItem = collect($component->get('catalogItems'))->firstWhere('variant_id', $emptyVariant->getKey());
        $this->assertTrue($emptyItem['is_out_of_stock']);

        /** Assert adding zero-stock item to cart is rejected cleanly. */
        $component->call('addToCart', $emptyVariant->getKey());
        $this->assertSame([], $component->get('cart'));

        /** Assert OrderCreationService rejects ordering zero-stock item with DomainException. */
        $stockRejected = false;
        try {
            app(OrderCreationService::class)->createOrder(
                company: $tokoMaju,
                branch: $branch,
                channel: OrderChannel::Pos,
                items: [['product_variant_id' => $emptyVariant->getKey(), 'qty' => '1.00']],
            );
        } catch (DomainException $exception) {
            $stockRejected = true;
            $this->assertStringContainsString('tidak mencukupi', $exception->getMessage());
        }
        $this->assertTrue($stockRejected);

        /** Assert valid order for Kopi Arabika (50.00 -> 47.50) deducts stock precisely via bcmath upon payment. */
        $validOrder = app(OrderCreationService::class)->createOrder(
            company: $tokoMaju,
            branch: $branch,
            channel: OrderChannel::Pos,
            items: [['product_variant_id' => $kopiVariant->getKey(), 'qty' => '2.50']],
        );

        app(OrderPaymentService::class)->recordManualPayment(
            order: $validOrder,
            method: PaymentMethod::Cash,
            amount: (string) $validOrder->grand_total,
            recordedBy: $owner,
        );

        $remainingStock = InventoryStock::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('product_variant_id', $kopiVariant->getKey())
            ->value('quantity');

        $this->assertSame('47.50', $remainingStock);
    }

    /**
     * Flatten Filament navigation groups into [groupLabel => [itemLabel => itemUrl]].
     *
     * @param  array<int, NavigationGroup>  $groups
     * @return array<string, array<string, string>>
     */
    private function extractNavigationMap(array $groups): array
    {
        $map = [];

        foreach ($groups as $group) {
            $groupLabel = $group->getLabel() ?? '__ungrouped__';
            $items = [];

            foreach ($group->getItems() as $item) {
                if (! $item instanceof NavigationItem) {
                    continue;
                }

                $items[$item->getLabel()] = (string) $item->getUrl();
            }

            if ($items !== []) {
                $map[$groupLabel] = $items;
            }
        }

        return $map;
    }
}
