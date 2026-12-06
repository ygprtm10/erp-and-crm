<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Core\Models\Branch;
use Modules\Core\Models\ProductVariant;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Filament\Pages\PosCashierPage;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\ViewOrder;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Services\OrderCreationService;
use Tests\TestCase;

/**
 * Feature tests verifying OrderResource BYOG Midtrans payment generation action and PosCashierPage QRIS Midtrans checkout.
 */
class MidtransPaymentGenerationWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT_SERVER_KEY = 'SB-Mid-server-demo-rusunawa-sejahtera';

    /**
     * Configure Midtrans sandbox endpoint URLs before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.midtrans.snap_sandbox_url' => 'https://app.sandbox.midtrans.com/snap/v1',
            'services.midtrans.core_sandbox_url' => 'https://api.sandbox.midtrans.com/v2',
        ]);
    }

    /**
     * Ensure OrderResource ViewOrder executes createMidtransPayment action for Snap Link and QRIS Instan on BYOG tenant.
     */
    public function test_order_resource_view_order_generates_snap_and_qris_online_payments(): void
    {
        /** Arrange seeded Nusantara Group (own_midtrans) and an unpaid invoice order. */
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-token-res-001',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token-res-001',
            ], 201),
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '201',
                'transaction_id' => 'QRIS-RES-002',
                'qr_string' => '000201010212-QRIS-RES-002',
                'expiry_time' => '2026-11-28 14:00:00',
            ], 200),
        ]);

        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'KMR-TIPE-A')->firstOrFail();

        $order = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $branch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1.00']],
            orderNumber: 'TRX-ONLINE-001',
        );

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        /** Act 1: Generate partial Snap Link payment (100,000). */
        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])
            ->callAction('createMidtransPayment', data: [
                'channel_type' => 'snap',
                'amount' => '100000',
            ])
            ->assertHasNoActionErrors();

        $snapPayment = Payment::query()
            ->withoutGlobalScope('company')
            ->where('order_id', $order->getKey())
            ->where('snap_token', 'snap-token-res-001')
            ->firstOrFail();

        $this->assertSame(PaymentTransactionStatus::Pending, $snapPayment->status);
        $this->assertSame('https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token-res-001', $snapPayment->payment_url);

        /** Act 2: Attempting a second concurrent Snap payment on the same order is blocked while -P1 is unexpired. */
        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])
            ->callAction('createMidtransPayment', data: [
                'channel_type' => 'snap:qris',
                'amount' => '50000',
            ])
            ->assertNotified('Masih terdapat pembayaran Midtrans aktif yang belum kedaluwarsa. Selesaikan atau batalkan pembayaran aktif terlebih dahulu.');

        /** Act 3: Generate Direct-to-Channel Snap QRIS payment on a second unpaid invoice order. */
        $secondOrder = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $branch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1.00']],
            orderNumber: 'TRX-ONLINE-002',
        );

        Livewire::test(ViewOrder::class, ['record' => $secondOrder->getKey()])
            ->callAction('createMidtransPayment', data: [
                'channel_type' => 'snap:qris',
                'amount' => '50000',
            ])
            ->assertHasNoActionErrors();

        $qrisSnapPayment = Payment::query()
            ->withoutGlobalScope('company')
            ->where('order_id', $secondOrder->getKey())
            ->where('payment_channel', 'qris')
            ->firstOrFail();

        $this->assertSame(PaymentMethod::Qris, $qrisSnapPayment->payment_method);
        $this->assertSame('snap-token-res-001', $qrisSnapPayment->snap_token);
    }

    /**
     * Ensure PosCashierPage supports BYOG QRIS Midtrans (Online) checkout, displays pending QRIS panel, and refreshes on settlement.
     */
    public function test_pos_cashier_qris_midtrans_checkout_and_status_check_flow(): void
    {
        /** Arrange seeded Nusantara Group with an open shift and fake Core API QRIS response. */
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '201',
                'transaction_id' => 'POS-QRIS-TX-777',
                'qr_string' => '000201010212-POS-QRIS-777',
                'expiry_time' => '2026-11-28 15:00:00',
                'actions' => [
                    ['name' => 'generate-qr-code', 'url' => 'https://api.sandbox.midtrans.com/v2/qris/POS-QRIS-TX-777/qr-code'],
                ],
            ], 200),
        ]);

        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'WRG-GALON-19L')->firstOrFail();

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('pos'));
        Filament::setTenant($rusunawa, isQuiet: true);

        /** Act 1: Add product to POS cart and checkout with QRIS Midtrans (Online). */
        $component = Livewire::test(PosCashierPage::class)
            ->call('addToCart', $variant->getKey())
            ->set('paymentMethod', 'qris_midtrans')
            ->call('checkout')
            ->assertSet('cart', [])
            ->assertSee('Status Pembayaran QRIS Midtrans')
            ->assertSee('000201010212-POS-QRIS-777');

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->whereNotIn('order_number', ['INV-RSN-001', 'INV-RSN-002', 'POS-RSN-001'])
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(OrderStatus::Pending, $order->order_status);
        $this->assertSame(PaymentStatus::Unpaid, $order->payment_status);

        $grossAmount = number_format((float) $order->grand_total, 2, '.', '');

        /** Act 2: Deliver tenant Midtrans settlement webhook, then click checkQrisPaymentStatus on PosCashierPage. */
        $this->postJson('/api/webhooks/midtrans/tenant/rusunawa-sejahtera', [
            'order_id' => $order->order_number,
            'status_code' => '200',
            'gross_amount' => $grossAmount,
            'transaction_status' => 'settlement',
            'payment_type' => 'qris',
            'transaction_id' => 'POS-QRIS-TX-777',
            'signature_key' => hash('sha512', $order->order_number.'200'.$grossAmount.self::TENANT_SERVER_KEY),
        ])->assertOk();

        $expectedFormattedTotal = 'Rp '.number_format((float) $order->grand_total, 2, ',', '.');

        $component
            ->call('checkQrisPaymentStatus')
            ->assertSet('pendingQrisPayment', null)
            ->assertSet('cart', [])
            ->assertDontSee('Status Pembayaran QRIS Midtrans')
            ->assertNotified("Pembayaran order {$order->order_number} sebesar {$expectedFormattedTotal} telah lunas.");

        $this->assertSame(OrderStatus::Completed, $order->refresh()->order_status);
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
    }
}
