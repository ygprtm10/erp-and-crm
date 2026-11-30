<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Core\Enums\CategoryType;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Category;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Transaction\Enums\KitchenStatus;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Filament\Resources\OrderResource;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\CreateOrder;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\ListOrders;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\ViewOrder;
use Modules\Transaction\Filament\Resources\OrderResource\RelationManagers\OrderItemsRelationManager;
use Modules\Transaction\Filament\Resources\OrderResource\RelationManagers\OrderStagesRelationManager;
use Modules\Transaction\Filament\Resources\PaymentVerificationResource;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\PosTable;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Support\OrderUiContext;
use Modules\Web\Services\LaundryOperationsService;
use Modules\Web\Services\QrOrderService;
use Tests\TestCase;

/**
 * Feature tests verifying context-aware OrderResource UI across retail POS, Laundry, Service, and F&B tenants.
 */
class OrderResourceContextAwareUiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Filament tenant context after each test case.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);

        parent::tearDown();
    }

    /**
     * Ensure Toko Maju sees Riwayat Penjualan, POS shift column, and zero laundry/QR/stage clutter.
     */
    public function test_toko_maju_sees_clean_retail_pos_history_without_stage_laundry_or_qr_ui(): void
    {
        /** Arrange seeded Toko Maju POS order (TRX-SEED-001) and owner user. */
        $this->seed(DatabaseSeeder::class);

        $owner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $posOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('order_number', 'TRX-SEED-001')
            ->firstOrFail();

        /** Assert sidebar label shows Riwayat Penjualan while keeping the /orders URL intact. */
        $this->actingAs($owner)
            ->get('/app/'.$tokoMaju->slug.'/orders')
            ->assertOk()
            ->assertSee('Riwayat Penjualan');

        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        $this->assertSame('Riwayat Penjualan', OrderResource::getNavigationLabel());
        $this->assertSame(['invoice' => 'Invoice', 'pos' => 'POS'], OrderUiContext::getAllowedChannels($tokoMaju));

        /** Assert ListOrders hides updateStage action, excludes laundry/QR options in filters, and hides laundry/QR columns. */
        $listTest = Livewire::test(ListOrders::class)
            ->assertCanSeeTableRecords([$posOrder])
            ->assertTableActionHidden('updateStage', $posOrder)
            ->assertTableColumnVisible('pos_shift_id')
            ->assertTableColumnHidden('posTable.table_number')
            ->assertTableColumnHidden('kitchen_status_summary')
            ->assertTableColumnHidden('latest_stage')
            ->assertTableColumnHidden('rack_location')
            ->assertTableColumnHidden('estimated_ready_at')
            ->assertTableColumnHidden('picked_up_at');

        $channelFilterOptions = $listTest->instance()->getTable()->getFilter('channel')->getOptions();
        $this->assertArrayNotHasKey(OrderChannel::Laundry->value, $channelFilterOptions);
        $this->assertArrayNotHasKey(OrderChannel::QrOrder->value, $channelFilterOptions);
        $this->assertArrayHasKey(OrderChannel::Pos->value, $channelFilterOptions);

        $statusFilterOptions = $listTest->instance()->getTable()->getFilter('order_status')->getOptions();
        $this->assertArrayNotHasKey(OrderStatus::Cooking->value, $statusFilterOptions);
        $this->assertArrayNotHasKey(OrderStatus::Served->value, $statusFilterOptions);

        /** Assert ViewOrder hides updateStage header action, OrderStagesRelationManager is disabled, and kitchen_status is hidden. */
        $this->assertFalse(OrderStagesRelationManager::canViewForRecord($posOrder, ViewOrder::class));

        Livewire::test(ViewOrder::class, ['record' => $posOrder->getKey()])
            ->assertActionHidden('updateStage')
            ->assertDontSee('Tahapan Pengerjaan');

        Livewire::test(OrderItemsRelationManager::class, [
            'ownerRecord' => $posOrder,
            'pageClass' => ViewOrder::class,
        ])->assertTableColumnHidden('kitchen_status');
    }

    /**
     * Ensure Kilat Laundry keeps OrderResource financial/read-only without duplicate stage mutation buttons.
     */
    public function test_kilat_laundry_shows_read_only_laundry_history_and_hides_duplicate_stage_mutation_in_order_resource(): void
    {
        /** Arrange seeded Kilat Laundry with a laundry order and an in-store retail POS order. */
        $this->seed(DatabaseSeeder::class);

        $laundryOwner = User::query()->where('email', 'laundry@test.com')->firstOrFail();
        $kilatLaundry = Company::query()->where('slug', 'kilat-laundry')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $kilatLaundry->getKey())->firstOrFail();
        $contact = Contact::query()->withoutGlobalScope('company')->where('company_id', $kilatLaundry->getKey())->firstOrFail();
        $laundryVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $kilatLaundry->getKey())->where('sku', 'LND-CUCI-KOMPLIT')->firstOrFail();

        $laundryOrder = app(LaundryOperationsService::class)->createLaundryOrder(
            company: $kilatLaundry,
            branchId: (int) $branch->getKey(),
            contactId: (int) $contact->getKey(),
            items: [['product_variant_id' => (int) $laundryVariant->getKey(), 'qty' => '3.00']],
            estimatedReadyAt: now()->addDays(2),
            notes: 'Cuci reguler',
        );

        /** Create a retail POS order (e.g. detergent/perfume) for the same laundry tenant. */
        $retailCategory = Category::query()->withoutGlobalScope('company')->create([
            'company_id' => $kilatLaundry->getKey(),
            'name' => 'Parfum Laundry',
            'type' => CategoryType::Product,
        ]);
        $retailProduct = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $kilatLaundry->getKey(),
            'category_id' => $retailCategory->getKey(),
            'name' => 'Parfum Sakura 250ml',
            'slug' => 'parfum-sakura-250ml',
            'type' => ProductType::Goods,
            'track_stock' => false,
            'show_on_web' => false,
        ]);
        $retailVariant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $kilatLaundry->getKey(),
            'product_id' => $retailProduct->getKey(),
            'name' => 'Botol 250ml',
            'sku' => 'LND-PARFUM-250',
            'unit' => ProductUnit::Pcs,
            'cost_price' => '15000.0000',
            'selling_price' => '30000.0000',
            'is_active' => true,
        ]);

        $posOrder = app(OrderCreationService::class)->createOrder(
            company: $kilatLaundry,
            branch: $branch,
            channel: OrderChannel::Pos,
            items: [['product_variant_id' => (int) $retailVariant->getKey(), 'qty' => '1.00']],
            orderNumber: 'TRX-LND-POS-ECER',
            initialStatus: OrderStatus::Completed,
        );

        $this->actingAs($laundryOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($kilatLaundry, isQuiet: true);

        $this->assertSame('Pesanan & Transaksi', OrderResource::getNavigationLabel());

        /** Assert ListOrders hides updateStage on both laundry & POS orders while preserving read-only laundry columns & financial actions. */
        Livewire::test(ListOrders::class)
            ->assertCanSeeTableRecords([$laundryOrder, $posOrder])
            ->assertTableActionHidden('updateStage', $laundryOrder)
            ->assertTableActionHidden('updateStage', $posOrder)
            ->assertTableActionVisible('recordPayment', $laundryOrder)
            ->assertTableActionVisible('copyPaymentLink', $laundryOrder)
            ->assertTableColumnVisible('rack_location')
            ->assertTableColumnVisible('estimated_ready_at')
            ->assertTableColumnVisible('picked_up_at')
            ->assertTableColumnVisible('latest_stage')
            ->assertTableColumnHidden('posTable.table_number')
            ->assertTableColumnHidden('kitchen_status_summary');

        /** Assert relation manager displays read-only laundry stage history while POS hides stages completely. */
        $this->assertTrue(OrderStagesRelationManager::canViewForRecord($laundryOrder, ViewOrder::class));
        $this->assertFalse(OrderStagesRelationManager::canViewForRecord($posOrder, ViewOrder::class));

        /** Assert ViewOrder on laundry order hides duplicate updateStage while keeping financial actions and read-only stage history. */
        Livewire::test(ViewOrder::class, ['record' => $laundryOrder->getKey()])
            ->assertActionHidden('updateStage')
            ->assertActionVisible('recordPayment')
            ->assertActionVisible('copyPaymentLink')
            ->assertSee('Tahapan Pengerjaan');

        Livewire::test(OrderStagesRelationManager::class, [
            'ownerRecord' => $laundryOrder,
            'pageClass' => ViewOrder::class,
        ])
            ->assertSee('Diterima')
            ->assertTableActionHidden('startServiceStage')
            ->assertTableActionHidden('completeServiceStage', $laundryOrder->stages()->firstOrFail());
    }

    /**
     * Ensure Prima Service displays stage tracking and preserves payment actions on service invoices.
     */
    public function test_prima_service_displays_work_stages_for_service_invoices(): void
    {
        /** Arrange seeded Prima Service tenant and its service project invoice. */
        $this->seed(DatabaseSeeder::class);

        $serviceOwner = User::query()->where('email', 'jasa@test.com')->firstOrFail();
        $primaService = Company::query()->where('slug', 'prima-service')->firstOrFail();
        $serviceInvoice = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $primaService->getKey())
            ->where('order_number', 'TRX-JASA-INV-001')
            ->firstOrFail();

        $this->actingAs($serviceOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($primaService, isQuiet: true);

        $this->assertSame('Tagihan & Transaksi', OrderResource::getNavigationLabel());
        $this->assertSame('Transaksi & Tagihan', OrderResource::getNavigationGroup());
        $this->assertSame('Transaksi & Tagihan', PaymentVerificationResource::getNavigationGroup());
        $this->assertTrue(OrderStagesRelationManager::canViewForRecord($serviceInvoice, ViewOrder::class));

        Livewire::test(ListOrders::class)
            ->assertCanSeeTableRecords([$serviceInvoice])
            ->assertTableActionVisible('updateStage', $serviceInvoice)
            ->assertTableActionVisible('recordPayment', $serviceInvoice)
            ->assertTableActionVisible('copyPaymentLink', $serviceInvoice)
            ->assertTableColumnHidden('rack_location')
            ->assertTableColumnHidden('posTable.table_number')
            ->assertTableColumnHidden('pos_shift_id');

        Livewire::test(ViewOrder::class, ['record' => $serviceInvoice->getKey()])
            ->assertActionVisible('updateStage')
            ->assertSee('Tahapan Pengerjaan');

        Livewire::test(OrderStagesRelationManager::class, [
            'ownerRecord' => $serviceInvoice,
            'pageClass' => ViewOrder::class,
        ])
            ->assertTableActionVisible('startServiceStage')
            ->callTableAction('startServiceStage', data: [
                'stage_name' => 'Uji Fungsi AC',
                'notes' => 'Testing tekanan freon',
            ])
            ->assertHasNoTableActionErrors();
    }

    /**
     * Ensure Kopi Nusantara displays QR table & kitchen status columns while hiding laundry columns and stage tracking.
     */
    public function test_kopi_nusantara_shows_qr_table_columns_and_hides_laundry_and_work_stages(): void
    {
        /** Arrange seeded Kopi Nusantara tenant and create a QR Order on MEJA-01. */
        $this->seed(DatabaseSeeder::class);

        $cafeOwner = User::query()->where('email', 'cafe@test.com')->firstOrFail();
        $kopiNusantara = Company::query()->where('slug', 'kopi-nusantara')->firstOrFail();
        $table = PosTable::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kopiNusantara->getKey())
            ->where('qr_token', 'qr_demo_kopi_meja_01')
            ->firstOrFail();
        $menuVariant = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kopiNusantara->getKey())
            ->where('sku', 'MENU-KOPI-SUSU')
            ->firstOrFail();

        $qrOrder = app(QrOrderService::class)->submitTableOrder(
            table: $table,
            items: [['product_variant_id' => (int) $menuVariant->getKey(), 'qty' => '2.00']],
            customerName: 'Dina QR',
        );

        $this->actingAs($cafeOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($kopiNusantara, isQuiet: true);

        $this->assertSame('Pesanan & Transaksi', OrderResource::getNavigationLabel());
        $this->assertFalse(OrderStagesRelationManager::canViewForRecord($qrOrder, ViewOrder::class));

        Livewire::test(ListOrders::class)
            ->assertCanSeeTableRecords([$qrOrder])
            ->assertTableActionHidden('updateStage', $qrOrder)
            ->assertTableColumnVisible('posTable.table_number')
            ->assertTableColumnVisible('kitchen_status_summary')
            ->assertTableColumnVisible('pos_shift_id')
            ->assertTableColumnHidden('rack_location')
            ->assertTableColumnHidden('estimated_ready_at')
            ->assertTableColumnHidden('picked_up_at')
            ->assertTableColumnHidden('latest_stage');

        Livewire::test(ViewOrder::class, ['record' => $qrOrder->getKey()])
            ->assertActionHidden('updateStage')
            ->assertSee($table->table_number)
            ->assertSee(ucfirst(KitchenStatus::Queued->value));

        Livewire::test(OrderItemsRelationManager::class, [
            'ownerRecord' => $qrOrder,
            'pageClass' => ViewOrder::class,
        ])->assertTableColumnVisible('kitchen_status');
    }

    /**
     * Ensure Kost Harmoni defaults CreateOrder to invoice, preserves pay link and manual payment, and BYOG tenants keep Midtrans actions.
     */
    public function test_non_pos_tenants_create_invoice_orders_with_payment_and_byog_actions(): void
    {
        /** Arrange seeded Kost Harmoni (manual_only), Gym Sehat (own_midtrans), and Bimbel Cerdas (own_midtrans). */
        $this->seed(DatabaseSeeder::class);

        $kostOwner = User::query()->where('email', 'kost@test.com')->firstOrFail();
        $kostHarmoni = Company::query()->where('slug', 'kost-harmoni')->firstOrFail();
        $kostBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $kostHarmoni->getKey())->firstOrFail();
        $kostResident = Contact::query()->withoutGlobalScope('company')->where('company_id', $kostHarmoni->getKey())->where('code', 'KST-001')->firstOrFail();
        $kostVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $kostHarmoni->getKey())->where('sku', 'KST-KAMAR-AC')->firstOrFail();

        $this->actingAs($kostOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($kostHarmoni, isQuiet: true);

        $this->assertSame('Transaksi & Tagihan', OrderResource::getNavigationGroup());
        $this->assertSame('Tagihan & Transaksi', OrderResource::getNavigationLabel());
        $this->assertSame('Transaksi & Tagihan', PaymentVerificationResource::getNavigationGroup());

        /** Act: Create a new invoice order via CreateOrder without any pos_shift_id or pos channel. */
        Livewire::test(CreateOrder::class)
            ->assertFormSet([
                'branch_id' => $kostBranch->getKey(),
                'channel' => OrderChannel::Invoice->value,
            ])
            ->fillForm([
                'branch_id' => $kostBranch->getKey(),
                'contact_id' => $kostResident->getKey(),
                'channel' => OrderChannel::Invoice->value,
                'notes' => 'Tagihan sewa kamar bulan berikutnya',
                'items' => [
                    [
                        'product_variant_id' => $kostVariant->getKey(),
                        'qty' => '1.00',
                        'notes' => 'Kamar A-102',
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $createdKostOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->where('order_number', '!=', 'TRX-KOST-INV-001')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(OrderChannel::Invoice, $createdKostOrder->channel);
        $this->assertNull($createdKostOrder->pos_shift_id);
        $this->assertSame('1500000.0000', $createdKostOrder->grand_total);

        /** Assert ViewOrder on Kost Harmoni exposes copyPaymentLink (/pay/kost-harmoni/...) and recordPayment while hiding Midtrans BYOG. */
        $kostViewTest = Livewire::test(ViewOrder::class, ['record' => $createdKostOrder->getKey()])
            ->assertActionVisible('copyPaymentLink')
            ->assertActionVisible('recordPayment')
            ->assertActionHidden('createMidtransPayment')
            ->mountAction('copyPaymentLink')
            ->assertActionMounted('copyPaymentLink');

        $payLinkHtml = $kostViewTest->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('/pay/kost-harmoni/'.$createdKostOrder->order_number, $payLinkHtml);

        Livewire::test(ViewOrder::class, ['record' => $createdKostOrder->getKey()])
            ->callAction('recordPayment', data: [
                'payment_method' => PaymentMethod::Transfer->value,
                'amount' => '1500000.0000',
                'notes' => 'Transfer lunas sewa kamar',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(PaymentStatus::Paid, $createdKostOrder->refresh()->payment_status);

        /** Assert own_midtrans non-POS tenants (Gym Sehat and Bimbel Cerdas) still expose createMidtransPayment alongside copyPaymentLink. */
        foreach ([
            ['email' => 'owner2@test.com', 'slug' => 'gym-sehat', 'sku' => 'GYM-MONTHLY-01'],
            ['email' => 'bimbel@test.com', 'slug' => 'bimbel-cerdas', 'sku' => 'BMB-REG-30'],
        ] as $byogTenant) {
            $user = User::query()->where('email', $byogTenant['email'])->firstOrFail();
            $company = Company::query()->where('slug', $byogTenant['slug'])->firstOrFail();
            $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->firstOrFail();
            $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->where('sku', $byogTenant['sku'])->firstOrFail();

            $order = app(OrderCreationService::class)->createOrder(
                company: $company,
                branch: $branch,
                channel: OrderChannel::Invoice,
                items: [['product_variant_id' => $variant->getKey(), 'qty' => '1.00']],
            );

            $this->actingAs($user);
            Filament::setTenant($company, isQuiet: true);

            Livewire::test(ViewOrder::class, ['record' => $order->getKey()])
                ->assertActionVisible('copyPaymentLink')
                ->assertActionVisible('recordPayment')
                ->assertActionVisible('createMidtransPayment');
        }
    }
}
