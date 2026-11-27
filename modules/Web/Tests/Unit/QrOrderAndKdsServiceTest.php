<?php

declare(strict_types=1);

namespace Modules\Web\Tests\Unit;

use App\Models\Company;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Models\SaasModule;
use Modules\Transaction\Enums\KitchenStatus;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PosTableStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderItem;
use Modules\Transaction\Models\OrderLog;
use Modules\Transaction\Models\PosTable;
use Modules\Web\Services\KitchenDisplayService;
use Modules\Web\Services\QrOrderService;
use Tests\TestCase;

/**
 * Unit and integration tests verifying QR table ordering, KDS progression, and module entitlement guards.
 */
class QrOrderAndKdsServiceTest extends TestCase
{
    use RefreshDatabase;

    private QrOrderService $qrOrderService;

    private KitchenDisplayService $kdsService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SaasModuleSeeder::class);
        $this->qrOrderService = app(QrOrderService::class);
        $this->kdsService = app(KitchenDisplayService::class);
    }

    /**
     * Ensure table tokens resolve only when both qr_order and pos modules are active.
     */
    public function test_resolve_table_by_token_requires_active_qr_order_and_pos_modules(): void
    {
        [$activeCompany, $activeBranch] = $this->createCompanyWithModules('cafe-qr', ['pos', 'qr_order']);
        [$posOnlyCompany, $posOnlyBranch] = $this->createCompanyWithModules('cafe-pos-only', ['pos']);

        $validTable = PosTable::query()->withoutGlobalScope('company')->create([
            'company_id' => $activeCompany->getKey(),
            'branch_id' => $activeBranch->getKey(),
            'table_number' => 'M-01',
            'qr_token' => 'qr_valid_token_01',
            'capacity' => 4,
            'status' => PosTableStatus::Available,
        ]);

        PosTable::query()->withoutGlobalScope('company')->create([
            'company_id' => $posOnlyCompany->getKey(),
            'branch_id' => $posOnlyBranch->getKey(),
            'table_number' => 'M-01',
            'qr_token' => 'qr_no_module_token',
            'capacity' => 4,
            'status' => PosTableStatus::Available,
        ]);

        $resolved = $this->qrOrderService->resolveTableByToken('qr_valid_token_01');
        $this->assertSame($validTable->getKey(), $resolved->getKey());

        $this->expectException(ModelNotFoundException::class);
        $this->qrOrderService->resolveTableByToken('qr_no_module_token');
    }

    /**
     * Ensure menu query includes menu and web-visible goods while excluding service and hidden goods.
     */
    public function test_get_menu_products_filters_to_menu_and_web_goods_only(): void
    {
        [$company, $branch] = $this->createCompanyWithModules('cafe-menu', ['pos', 'qr_order']);

        $table = PosTable::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'branch_id' => $branch->getKey(),
            'table_number' => 'M-02',
            'qr_token' => 'qr_menu_filter',
            'capacity' => 2,
            'status' => PosTableStatus::Available,
        ]);

        $menu = $this->createProductWithVariant($company, 'Nasi Goreng', ProductType::Menu, false, 'MENU-NASGOR', '30000.0000');
        $webGood = $this->createProductWithVariant($company, 'Air Mineral', ProductType::Goods, true, 'GOOD-WATER', '6000.0000');
        $this->createProductWithVariant($company, 'Bahan Baku', ProductType::Goods, false, 'GOOD-RAW', '15000.0000');
        $this->createProductWithVariant($company, 'Cuci Kiloan', ProductType::Service, true, 'SRV-LAUNDRY', '8000.0000');

        $products = $this->qrOrderService->getMenuProducts($table);
        $returnedIds = $products->map(static fn ($item): int => $item->product->getKey())->all();

        $this->assertCount(2, $products);
        $this->assertContains($menu['product']->getKey(), $returnedIds);
        $this->assertContains($webGood['product']->getKey(), $returnedIds);
    }

    /**
     * Ensure submitting a table order occupies the table, queues KDS items, and syncs parent status through KDS.
     */
    public function test_submit_table_order_and_kds_progression_transition_order_from_pending_to_cooking_to_served(): void
    {
        [$company, $branch] = $this->createCompanyWithModules('cafe-kds', ['pos', 'qr_order']);

        $table = PosTable::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'branch_id' => $branch->getKey(),
            'table_number' => 'M-03',
            'qr_token' => 'qr_kds_flow',
            'capacity' => 4,
            'status' => PosTableStatus::Available,
        ]);

        $food = $this->createProductWithVariant($company, 'Mie Pedas', ProductType::Menu, true, 'MENU-MIE', '20000.0000');
        $drink = $this->createProductWithVariant($company, 'Es Teh', ProductType::Menu, true, 'MENU-TEH', '8000.0000');

        $order = $this->qrOrderService->submitTableOrder(
            table: $table,
            items: [
                ['product_variant_id' => $food['variant']->getKey(), 'qty' => '1.00', 'notes' => 'Level 3'],
                ['product_variant_id' => $drink['variant']->getKey(), 'qty' => '2.00'],
            ],
            customerName: 'Dina',
            notes: 'Jangan pakai seledri',
        );

        $this->assertSame(OrderChannel::QrOrder, $order->channel);
        $this->assertSame(OrderStatus::Pending, $order->order_status);
        $this->assertSame(PosTableStatus::Occupied, $table->refresh()->status);
        $this->assertCount(2, $order->items);
        $this->assertTrue($order->items->every(static fn (OrderItem $item): bool => $item->kitchen_status === KitchenStatus::Queued));
        $this->assertTrue(OrderLog::query()->withoutGlobalScope('company')->where('order_id', $order->getKey())->where('event', 'qr_order_submitted')->exists());

        $activeOrders = $this->kdsService->getActiveKitchenOrders($company->getKey(), $branch->getKey());
        $this->assertCount(1, $activeOrders);
        $this->assertSame($order->getKey(), $activeOrders->first()->getKey());

        /** Advance item 1 to cooking -> parent order transitions from pending to cooking. */
        [$firstItem, $secondItem] = [$order->items[0], $order->items[1]];
        $this->kdsService->advanceItemKitchenStatus($firstItem, KitchenStatus::Cooking);
        $this->assertSame(OrderStatus::Cooking, $order->refresh()->order_status);

        /** Mark item 1 done while item 2 is still queued -> parent order stays cooking. */
        $this->kdsService->advanceItemKitchenStatus($firstItem, KitchenStatus::Done);
        $this->assertSame(OrderStatus::Cooking, $order->refresh()->order_status);

        /** Mark final item 2 done -> parent order automatically transitions to served. */
        $this->kdsService->advanceItemKitchenStatus($secondItem, KitchenStatus::Done);
        $this->assertSame(OrderStatus::Served, $order->refresh()->order_status);
        $this->assertCount(0, $this->kdsService->getActiveKitchenOrders($company->getKey()));
        $this->assertTrue(OrderLog::query()->withoutGlobalScope('company')->where('order_id', $order->getKey())->where('event', 'kds_order_served')->exists());
    }

    /**
     * Ensure markOrderServed atomically completes all KDS items and rejects cancelled orders.
     */
    public function test_mark_order_served_completes_all_items_and_rejects_cancelled_orders(): void
    {
        [$company, $branch] = $this->createCompanyWithModules('cafe-bulk', ['pos', 'qr_order']);
        $table = PosTable::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'branch_id' => $branch->getKey(),
            'table_number' => 'M-04',
            'qr_token' => 'qr_bulk_served',
            'capacity' => 4,
            'status' => PosTableStatus::Available,
        ]);

        $food = $this->createProductWithVariant($company, 'Bakso', ProductType::Menu, true, 'MENU-BAKSO', '25000.0000');
        $order = $this->qrOrderService->submitTableOrder($table, [['product_variant_id' => $food['variant']->getKey(), 'qty' => '1.00']]);

        $servedOrder = $this->kdsService->markOrderServed($order);
        $this->assertSame(OrderStatus::Served, $servedOrder->order_status);
        $this->assertSame(KitchenStatus::Done, $servedOrder->items->first()->kitchen_status);

        $cancelledOrder = Order::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'branch_id' => $branch->getKey(),
            'order_number' => 'TRX-CANCEL-KDS',
            'channel' => OrderChannel::QrOrder,
            'order_status' => OrderStatus::Cancelled,
            'subtotal' => '0.0000',
            'discount_total' => '0.0000',
            'tax_total' => '0.0000',
            'grand_total' => '0.0000',
        ]);

        $this->expectException(DomainException::class);
        $this->kdsService->markOrderServed($cancelledOrder);
    }

    /**
     * Create a company with a main branch and specified active SaaS module slugs.
     *
     * @param  list<string>  $moduleSlugs
     * @return array{0: Company, 1: Branch}
     */
    private function createCompanyWithModules(string $slug, array $moduleSlugs): array
    {
        $company = Company::factory()->create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'business_type' => 'fnb',
            'is_active' => true,
        ]);

        $branch = Branch::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => 'MAIN',
            'name' => 'Main Branch',
            'is_main' => true,
        ]);

        $moduleIds = SaasModule::query()->whereIn('slug', $moduleSlugs)->pluck('id')->all();

        if ($moduleIds !== []) {
            app(ActivateCompanyModulesAction::class)->execute(
                company: $company,
                moduleIds: $moduleIds,
                expiresAt: now()->addMonth(),
                status: CompanyModuleStatus::Active,
            );
        }

        return [$company, $branch];
    }

    /**
     * Create a product and single active variant for menu testing.
     *
     * @return array{product: Product, variant: ProductVariant}
     */
    private function createProductWithVariant(
        Company $company,
        string $name,
        ProductType $type,
        bool $showOnWeb,
        string $sku,
        string $price,
    ): array {
        $product = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'name' => $name,
            'slug' => strtolower(str_replace(' ', '-', $name)).'-'.$company->getKey(),
            'type' => $type,
            'track_stock' => false,
            'show_on_web' => $showOnWeb,
        ]);

        $variant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_id' => $product->getKey(),
            'name' => 'Regular',
            'sku' => $sku,
            'unit' => ProductUnit::Pcs,
            'cost_price' => '0.0000',
            'selling_price' => $price,
            'is_active' => true,
        ]);

        return ['product' => $product, 'variant' => $variant];
    }
}

