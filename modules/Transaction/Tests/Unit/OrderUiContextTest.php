<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Unit;

use App\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Modules\Core\Enums\ProductType;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Category;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Enums\CategoryType;
use Modules\Core\Enums\ProductUnit;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderItem;
use Modules\Transaction\Models\OrderStage;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderStageService;
use Modules\Transaction\Support\OrderUiContext;
use Tests\TestCase;

/**
 * Unit tests verifying OrderUiContext module gating, stage tracking, channels, statuses, and labels.
 */
class OrderUiContextTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure module capability helpers reflect each seeded tenant profile accurately.
     */
    public function test_module_capability_helpers_match_tenant_profiles(): void
    {
        /** Arrange seeded demo tenants across retail, laundry, F&B, service, and enterprise profiles. */
        $this->seed(DatabaseSeeder::class);

        $tokoMaju = $this->findCompanyBySlug('toko-maju');
        $kilatLaundry = $this->findCompanyBySlug('kilat-laundry');
        $kopiNusantara = $this->findCompanyBySlug('kopi-nusantara');
        $primaService = $this->findCompanyBySlug('prima-service');
        $nusantaraGroup = $this->findCompanyBySlug('nusantara-group');

        /** Assert Toko Maju only enables POS among channel UI modules. */
        $this->assertTrue(OrderUiContext::canUsePos($tokoMaju));
        $this->assertFalse(OrderUiContext::canUseLaundry($tokoMaju));
        $this->assertFalse(OrderUiContext::canUseQrOrder($tokoMaju));
        $this->assertFalse(OrderUiContext::canUseWeb($tokoMaju));

        /** Assert Kilat Laundry enables POS, Laundry, and Web without QR Order. */
        $this->assertTrue(OrderUiContext::canUsePos($kilatLaundry));
        $this->assertTrue(OrderUiContext::canUseLaundry($kilatLaundry));
        $this->assertFalse(OrderUiContext::canUseQrOrder($kilatLaundry));
        $this->assertTrue(OrderUiContext::canUseWeb($kilatLaundry));

        /** Assert Kopi Nusantara enables POS, QR Order, and Web without Laundry. */
        $this->assertTrue(OrderUiContext::canUsePos($kopiNusantara));
        $this->assertFalse(OrderUiContext::canUseLaundry($kopiNusantara));
        $this->assertTrue(OrderUiContext::canUseQrOrder($kopiNusantara));
        $this->assertTrue(OrderUiContext::canUseWeb($kopiNusantara));

        /** Assert Prima Service enables Web only among those four modules. */
        $this->assertFalse(OrderUiContext::canUsePos($primaService));
        $this->assertFalse(OrderUiContext::canUseLaundry($primaService));
        $this->assertFalse(OrderUiContext::canUseQrOrder($primaService));
        $this->assertTrue(OrderUiContext::canUseWeb($primaService));

        /** Assert Nusantara Group enables all four channel modules. */
        $this->assertTrue(OrderUiContext::canUsePos($nusantaraGroup));
        $this->assertTrue(OrderUiContext::canUseLaundry($nusantaraGroup));
        $this->assertTrue(OrderUiContext::canUseQrOrder($nusantaraGroup));
        $this->assertTrue(OrderUiContext::canUseWeb($nusantaraGroup));
    }

    /**
     * Ensure canTrackWorkStages evaluates channel rules, active laundry module, service items, and existing stages.
     */
    public function test_can_track_work_stages_across_all_channels_and_tenant_profiles(): void
    {
        /** Arrange seeded demo companies across all target profiles. */
        $this->seed(DatabaseSeeder::class);

        $tokoMaju = $this->findCompanyBySlug('toko-maju');
        $kilatLaundry = $this->findCompanyBySlug('kilat-laundry');
        $kopiNusantara = $this->findCompanyBySlug('kopi-nusantara');
        $primaService = $this->findCompanyBySlug('prima-service');
        $nusantaraGroup = $this->findCompanyBySlug('nusantara-group');

        /** Assert POS and QR Order channels never use work stage tracking regardless of active modules. */
        $posOrder = new Order(['channel' => OrderChannel::Pos]);
        $qrOrder = new Order(['channel' => OrderChannel::QrOrder]);
        $membershipOrder = new Order(['channel' => OrderChannel::Membership]);

        $this->assertFalse(OrderUiContext::canTrackWorkStages($tokoMaju, $posOrder));
        $this->assertFalse(OrderUiContext::canTrackWorkStages($kilatLaundry, $posOrder));
        $this->assertFalse(OrderUiContext::canTrackWorkStages($nusantaraGroup, $posOrder));
        $this->assertFalse(OrderUiContext::canTrackWorkStages($kopiNusantara, $qrOrder));
        $this->assertFalse(OrderUiContext::canTrackWorkStages($nusantaraGroup, $qrOrder));
        $this->assertFalse(OrderUiContext::canTrackWorkStages($nusantaraGroup, $membershipOrder));

        /** Assert Laundry channel allows read-only history when module active, but forbids OrderResource mutation. */
        $laundryOrder = new Order(['channel' => OrderChannel::Laundry]);
        $this->assertTrue(OrderUiContext::canViewWorkStagesHistory($kilatLaundry, $laundryOrder));
        $this->assertTrue(OrderUiContext::canViewWorkStagesHistory($nusantaraGroup, $laundryOrder));
        $this->assertFalse(OrderUiContext::canViewWorkStagesHistory($tokoMaju, $laundryOrder));
        $this->assertFalse(OrderUiContext::canViewWorkStagesHistory($kopiNusantara, $laundryOrder));
        $this->assertFalse(OrderUiContext::canViewWorkStagesHistory($primaService, $laundryOrder));

        $this->assertFalse(OrderUiContext::canMutateWorkStagesInOrderResource($kilatLaundry, $laundryOrder));
        $this->assertFalse(OrderUiContext::canMutateWorkStagesInOrderResource($nusantaraGroup, $laundryOrder));
        $this->assertFalse(OrderUiContext::canMutateWorkStagesInOrderResource($kilatLaundry, $posOrder));
        $this->assertFalse(OrderUiContext::canMutateWorkStagesInOrderResource($kopiNusantara, $qrOrder));

        $this->assertTrue(OrderUiContext::canTrackWorkStages($kilatLaundry, $laundryOrder));
        $this->assertTrue(OrderUiContext::canTrackWorkStages($nusantaraGroup, $laundryOrder));
        $this->assertFalse(OrderUiContext::canTrackWorkStages($tokoMaju, $laundryOrder));
        $this->assertFalse(OrderUiContext::canTrackWorkStages($kopiNusantara, $laundryOrder));
        $this->assertFalse(OrderUiContext::canTrackWorkStages($primaService, $laundryOrder));

        /** Assert Invoice/Web with retail goods and no stages returns false on Toko Maju. */
        $tokoBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $goodsVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('sku', 'KOPI-ARB-250')->firstOrFail();

        $retailInvoice = app(OrderCreationService::class)->createOrder(
            company: $tokoMaju,
            branch: $tokoBranch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $goodsVariant->getKey(), 'qty' => '1.00']],
            orderNumber: 'TRX-UNIT-RETAIL-INV',
        );
        $this->assertFalse(OrderUiContext::canTrackWorkStages($tokoMaju, $retailInvoice));

        /** Assert Invoice/Web becomes trackable once a stage record exists in trx_order_stages. */
        app(OrderStageService::class)->startStage($retailInvoice, 'Packing Khusus');
        $this->assertTrue(OrderUiContext::canTrackWorkStages($tokoMaju, $retailInvoice->fresh()));

        /** Assert Invoice/Web with a service-type line item returns true even before stages exist. */
        $primaBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $primaService->getKey())->firstOrFail();
        $serviceVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $primaService->getKey())->where('sku', 'SVC-BERKALA-01')->firstOrFail();

        $serviceWebOrder = app(OrderCreationService::class)->createOrder(
            company: $primaService,
            branch: $primaBranch,
            channel: OrderChannel::Web,
            items: [['product_variant_id' => $serviceVariant->getKey(), 'qty' => '1.00']],
            orderNumber: 'TRX-UNIT-SVC-WEB',
        );
        $this->assertTrue(OrderUiContext::canTrackWorkStages($primaService, $serviceWebOrder));
        $this->assertTrue(OrderUiContext::canMutateWorkStagesInOrderResource($primaService, $serviceWebOrder));

        /** Assert in-memory eager-loaded relations work without database queries (edge case). */
        $inMemoryOrder = new Order(['channel' => OrderChannel::Invoice]);
        $inMemoryOrder->setRelation('stages', new Collection());
        $serviceProduct = new Product(['type' => ProductType::Service]);
        $inMemoryVariant = new ProductVariant();
        $inMemoryVariant->setRelation('product', $serviceProduct);
        $inMemoryItem = new OrderItem();
        $inMemoryItem->setRelation('variant', $inMemoryVariant);
        $inMemoryOrder->setRelation('items', new Collection([$inMemoryItem]));

        $this->assertTrue(OrderUiContext::canTrackWorkStages($primaService, $inMemoryOrder));

        $emptyInMemoryOrder = new Order(['channel' => OrderChannel::Web]);
        $emptyInMemoryOrder->setRelation('stages', new Collection());
        $emptyInMemoryOrder->setRelation('items', new Collection());
        $this->assertFalse(OrderUiContext::canTrackWorkStages($primaService, $emptyInMemoryOrder));

        /** Assert mixed goods + service order still allows work stage tracking via the service item. */
        $mixedCategory = Category::query()->withoutGlobalScope('company')->create([
            'company_id' => $primaService->getKey(),
            'name' => 'Sparepart AC',
            'type' => CategoryType::Product,
        ]);
        $goodsProduct = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $primaService->getKey(),
            'category_id' => $mixedCategory->getKey(),
            'name' => 'Freon R32',
            'slug' => 'freon-r32',
            'type' => ProductType::Goods,
            'track_stock' => false,
            'show_on_web' => false,
        ]);
        $goodsPartVariant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $primaService->getKey(),
            'product_id' => $goodsProduct->getKey(),
            'name' => 'Tabung 1kg',
            'sku' => 'PART-FREON-R32',
            'unit' => ProductUnit::Pcs,
            'cost_price' => '50000.0000',
            'selling_price' => '100000.0000',
            'is_active' => true,
        ]);

        $mixedOrder = app(OrderCreationService::class)->createOrder(
            company: $primaService,
            branch: $primaBranch,
            channel: OrderChannel::Invoice,
            items: [
                ['product_variant_id' => $goodsPartVariant->getKey(), 'qty' => '1.00'],
                ['product_variant_id' => $serviceVariant->getKey(), 'qty' => '1.00'],
            ],
            orderNumber: 'TRX-UNIT-MIXED-INV',
        );
        $this->assertTrue(OrderUiContext::canTrackWorkStages($primaService, $mixedOrder));
    }

    /**
     * Ensure getAllowedChannels returns strictly the channels enabled by each tenant's active modules.
     */
    public function test_get_allowed_channels_filters_by_active_modules(): void
    {
        /** Arrange seeded demo companies across all five profiles. */
        $this->seed(DatabaseSeeder::class);

        $tokoMaju = $this->findCompanyBySlug('toko-maju');
        $kilatLaundry = $this->findCompanyBySlug('kilat-laundry');
        $kopiNusantara = $this->findCompanyBySlug('kopi-nusantara');
        $primaService = $this->findCompanyBySlug('prima-service');
        $nusantaraGroup = $this->findCompanyBySlug('nusantara-group');

        /** Assert exact channel sets for every profile. */
        $this->assertSame(
            ['invoice' => 'Invoice', 'pos' => 'POS'],
            OrderUiContext::getAllowedChannels($tokoMaju),
        );
        $this->assertSame(
            ['invoice' => 'Invoice', 'pos' => 'POS', 'laundry' => 'Laundry', 'web' => 'Web'],
            OrderUiContext::getAllowedChannels($kilatLaundry),
        );
        $this->assertSame(
            ['invoice' => 'Invoice', 'pos' => 'POS', 'qr_order' => 'QR Order', 'web' => 'Web'],
            OrderUiContext::getAllowedChannels($kopiNusantara),
        );
        $this->assertSame(
            ['invoice' => 'Invoice', 'web' => 'Web'],
            OrderUiContext::getAllowedChannels($primaService),
        );
        $this->assertSame(
            [
                'invoice' => 'Invoice',
                'pos' => 'POS',
                'laundry' => 'Laundry',
                'qr_order' => 'QR Order',
                'web' => 'Web',
            ],
            OrderUiContext::getAllowedChannels($nusantaraGroup),
        );
    }

    /**
     * Ensure getAllowedOrderStatuses hides operational kitchen/laundry statuses from pure retail POS tenants.
     */
    public function test_get_allowed_order_statuses_adapts_to_tenant_operations(): void
    {
        /** Arrange seeded demo companies. */
        $this->seed(DatabaseSeeder::class);

        $tokoMaju = $this->findCompanyBySlug('toko-maju');
        $kilatLaundry = $this->findCompanyBySlug('kilat-laundry');
        $kopiNusantara = $this->findCompanyBySlug('kopi-nusantara');
        $primaService = $this->findCompanyBySlug('prima-service');
        $nusantaraGroup = $this->findCompanyBySlug('nusantara-group');

        /** Assert Toko Maju only sees core sales statuses. */
        $this->assertSame(
            [
                OrderStatus::Pending->value => 'Pending',
                OrderStatus::Completed->value => 'Completed',
                OrderStatus::Cancelled->value => 'Cancelled',
            ],
            OrderUiContext::getAllowedOrderStatuses($tokoMaju),
        );

        /** Assert Prima Service includes Processing and Cooking (in-progress) without Served. */
        $this->assertSame(
            [
                OrderStatus::Pending->value => 'Pending',
                OrderStatus::Processing->value => 'Processing',
                OrderStatus::Cooking->value => 'Cooking',
                OrderStatus::Completed->value => 'Completed',
                OrderStatus::Cancelled->value => 'Cancelled',
            ],
            OrderUiContext::getAllowedOrderStatuses($primaService),
        );

        /** Assert Laundry & Enterprise expose Processing, Cooking, Served; F&B exposes Cooking and Served. */
        $laundryOperational = [
            OrderStatus::Pending->value => 'Pending',
            OrderStatus::Processing->value => 'Processing',
            OrderStatus::Cooking->value => 'Cooking',
            OrderStatus::Served->value => 'Served',
            OrderStatus::Completed->value => 'Completed',
            OrderStatus::Cancelled->value => 'Cancelled',
        ];
        $fnbOperational = [
            OrderStatus::Pending->value => 'Pending',
            OrderStatus::Cooking->value => 'Cooking',
            OrderStatus::Served->value => 'Served',
            OrderStatus::Completed->value => 'Completed',
            OrderStatus::Cancelled->value => 'Cancelled',
        ];

        $this->assertSame($laundryOperational, OrderUiContext::getAllowedOrderStatuses($kilatLaundry));
        $this->assertSame($fnbOperational, OrderUiContext::getAllowedOrderStatuses($kopiNusantara));
        $this->assertSame($laundryOperational, OrderUiContext::getAllowedOrderStatuses($nusantaraGroup));
    }

    /**
     * Ensure getNavigationLabel adapts across pure POS, multi-channel POS, and non-POS billing tenants.
     */
    public function test_get_navigation_label_adapts_for_pure_pos_vs_multi_channel_tenants(): void
    {
        /** Arrange seeded demo companies across POS and non-POS profiles. */
        $this->seed(DatabaseSeeder::class);

        $this->assertSame('Riwayat Penjualan', OrderUiContext::getNavigationLabel($this->findCompanyBySlug('toko-maju')));
        $this->assertSame('Riwayat Penjualan', OrderUiContext::getNavigationLabel($this->findCompanyBySlug('gaya-studio')));
        $this->assertSame('Pesanan & Transaksi', OrderUiContext::getNavigationLabel($this->findCompanyBySlug('kilat-laundry')));
        $this->assertSame('Pesanan & Transaksi', OrderUiContext::getNavigationLabel($this->findCompanyBySlug('kopi-nusantara')));
        $this->assertSame('Pesanan & Transaksi', OrderUiContext::getNavigationLabel($this->findCompanyBySlug('nusantara-group')));

        foreach (['kost-harmoni', 'gym-sehat', 'bimbel-cerdas', 'prima-service', 'sinergi-karya'] as $nonPosSlug) {
            $this->assertSame('Tagihan & Transaksi', OrderUiContext::getNavigationLabel($this->findCompanyBySlug($nonPosSlug)));
        }
    }

    /**
     * Ensure getTransactionNavigationGroup separates POS tenants from non-POS billing tenants.
     */
    public function test_get_transaction_navigation_group_adapts_for_pos_vs_non_pos_tenants(): void
    {
        /** Arrange seeded demo companies across all 10 industry profiles. */
        $this->seed(DatabaseSeeder::class);

        foreach (['toko-maju', 'kilat-laundry', 'kopi-nusantara', 'gaya-studio', 'nusantara-group'] as $posSlug) {
            $this->assertSame('Transaksi & POS', OrderUiContext::getTransactionNavigationGroup($this->findCompanyBySlug($posSlug)));
        }

        foreach (['kost-harmoni', 'gym-sehat', 'bimbel-cerdas', 'prima-service', 'sinergi-karya'] as $nonPosSlug) {
            $this->assertSame('Transaksi & Tagihan', OrderUiContext::getTransactionNavigationGroup($this->findCompanyBySlug($nonPosSlug)));
        }
    }

    /**
     * Find a seeded company record by slug.
     */
    private function findCompanyBySlug(string $slug): Company
    {
        return Company::query()->where('slug', $slug)->firstOrFail();
    }
}

