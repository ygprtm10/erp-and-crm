<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use DomainException;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Livewire\Livewire;
use Modules\Core\Models\Branch;
use Modules\Core\Models\ProductVariant;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransDisplayMode;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\PaymentGatewayMode as CompanyPaymentGatewayMode;
use Modules\Platform\Models\CompanySetting;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentGatewayMode;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Filament\Pages\PosCashierPage;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\ListOrders;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\ViewOrder;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Services\MidtransPaymentGeneratorService;
use Modules\Transaction\Services\OrderCreationService;
use Tests\TestCase;

/**
 * Feature tests verifying tenant-owned BYOG Midtrans (Snap, Core QRIS, Core VA), display channel guards, and manual_only isolation.
 */
class DualModePlatformPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT_SERVER_KEY = 'SB-Mid-server-demo-rusunawa-sejahtera';

    /**
     * Seed demo data and configure Midtrans endpoints before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        config([
            'services.midtrans.snap_sandbox_url' => 'https://app.sandbox.midtrans.com/snap/v1',
            'services.midtrans.core_sandbox_url' => 'https://api.sandbox.midtrans.com/v2',
        ]);
    }

    /**
     * Ensure BYOG Snap, QRIS, and Bank VA settle via tenant webhook directly without Platform escrow or fees.
     */
    public function test_byog_own_midtrans_snap_qris_and_va_settle_directly_via_tenant_webhook(): void
    {
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-byog-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-byog-01',
            ], 201),
            'https://api.sandbox.midtrans.com/v2/charge' => Http::sequence()
                ->push([
                    'status_code' => '201',
                    'transaction_id' => 'QRIS-BYOG-02',
                    'qr_string' => '000201010212-QRIS-BYOG-02',
                    'expiry_time' => '2026-11-29 12:00:00',
                    'actions' => [
                        ['name' => 'generate-qr-code', 'url' => 'https://api.sandbox.midtrans.com/v2/qris/QRIS-BYOG-02/qr-code'],
                    ],
                ], 200)
                ->push([
                    'status_code' => '201',
                    'transaction_id' => 'VA-BYOG-03',
                    'expiry_time' => '2026-11-29 18:00:00',
                    'va_numbers' => [
                        ['bank' => 'bca', 'va_number' => '88001122334455'],
                    ],
                ], 200),
        ]);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'WRG-GALON-19L')->firstOrFail();

        $orderCreator = app(OrderCreationService::class);
        $generator = app(MidtransPaymentGeneratorService::class);

        $snapOrder = $orderCreator->createOrder($rusunawa, $branch, OrderChannel::Invoice, [
            ['product_variant_id' => $variant->getKey(), 'qty' => '1.00'],
        ]);
        $snapPayment = $generator->generateSnapPayment($snapOrder);
        $this->assertSame(MidtransPaymentMode::Snap, $snapPayment->payment_mode);
        $this->assertSame('snap', $snapPayment->payment_channel);
        $this->assertSame('0.0000', $snapPayment->platform_fee_amount);

        $qrisOrder = $orderCreator->createOrder($rusunawa, $branch, OrderChannel::Invoice, [
            ['product_variant_id' => $variant->getKey(), 'qty' => '1.00'],
        ]);
        $qrisPayment = $generator->generateQrisPayment($qrisOrder);
        $this->assertSame(MidtransPaymentMode::CoreApi, $qrisPayment->payment_mode);
        $this->assertSame('qris', $qrisPayment->payment_channel);
        $this->assertSame('https://api.sandbox.midtrans.com/v2/qris/QRIS-BYOG-02/qr-code', $qrisPayment->qris_url);

        $vaOrder = $orderCreator->createOrder($rusunawa, $branch, OrderChannel::Invoice, [
            ['product_variant_id' => $variant->getKey(), 'qty' => '1.00'],
        ]);
        $vaPayment = $generator->generateVirtualAccountPayment($vaOrder, MidtransCoreChannel::BcaVa);
        $this->assertSame(PaymentGatewayMode::OwnMidtrans, $vaPayment->gateway_mode);
        $this->assertSame(PaymentMethod::Va, $vaPayment->payment_method);
        $this->assertSame('bca_va', $vaPayment->payment_channel);
        $this->assertSame('bca', $vaPayment->va_bank);
        $this->assertSame('88001122334455', $vaPayment->va_number);

        /** Settle all three orders via /api/webhooks/midtrans/tenant/rusunawa-sejahtera using TENANT_SERVER_KEY. */
        foreach ([
            [$snapOrder->order_number, number_format((float) $snapOrder->grand_total, 2, '.', ''), 'snap', 'SNAP-BYOG-SETTLED'],
            [$qrisOrder->order_number, number_format((float) $qrisOrder->grand_total, 2, '.', ''), 'qris', 'QRIS-BYOG-02'],
            [$vaOrder->order_number, number_format((float) $vaOrder->grand_total, 2, '.', ''), 'bank_transfer', 'VA-BYOG-03'],
        ] as [$orderNumber, $grossAmount, $paymentType, $transactionId]) {
            $this->postJson('/api/webhooks/midtrans/tenant/rusunawa-sejahtera', [
                'order_id' => $orderNumber,
                'status_code' => '200',
                'gross_amount' => $grossAmount,
                'transaction_status' => 'settlement',
                'payment_type' => $paymentType,
                'transaction_id' => $transactionId,
                'signature_key' => hash('sha512', $orderNumber.'200'.$grossAmount.self::TENANT_SERVER_KEY),
            ])->assertOk()->assertJsonPath('payment_status', PaymentTransactionStatus::Paid->value);
        }

        $this->assertSame(PaymentStatus::Paid, $snapOrder->refresh()->payment_status);
        $this->assertSame(PaymentStatus::Paid, $qrisOrder->refresh()->payment_status);
        $this->assertSame(PaymentStatus::Paid, $vaOrder->refresh()->payment_status);
    }

    /**
     * Ensure Permata VA response format, BYOG channel restrictions, and invalid VA channel guard behave cleanly.
     */
    public function test_enforces_tenant_byog_display_mode_and_supports_permata_va(): void
    {
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '201',
                'transaction_id' => 'PERMATA-VA-001',
                'permata_va_number' => '89001234567890',
                'expiry_time' => '2026-11-29 18:00:00',
            ], 200),
        ]);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'WRG-GALON-19L')->firstOrFail();

        $order = app(OrderCreationService::class)->createOrder($rusunawa, $branch, OrderChannel::Invoice, [
            ['product_variant_id' => $variant->getKey(), 'qty' => '1.00'],
        ]);

        $generator = app(MidtransPaymentGeneratorService::class);
        $permataPayment = $generator->generateVirtualAccountPayment($order, MidtransCoreChannel::PermataVa);

        $this->assertSame('permata_va', $permataPayment->payment_channel);
        $this->assertSame('permata', $permataPayment->va_bank);
        $this->assertSame('89001234567890', $permataPayment->va_number);

        /** Restrict Rusunawa Sejahtera enabled channels to QRIS only and confirm disabled BCA VA Snap channel is blocked. */
        CompanySetting::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->update([
            'midtrans_enabled_core_channels' => [MidtransCoreChannel::Qris->value],
        ]);

        try {
            $generator->generateSnapPayment($order, '10000.0000', MidtransCoreChannel::BcaVa);
            $this->fail('Expected DomainException when selected Snap channel is disabled in tenant BYOG settings.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('not enabled', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $generator->generateVirtualAccountPayment($order, MidtransCoreChannel::Qris);
    }

    /**
     * Ensure OrderResource ViewOrder and PosCashierPage generate BYOG Snap/QRIS/VA for own_midtrans and hide Midtrans for manual_only.
     */
    public function test_order_resource_and_pos_cashier_ui_respect_own_midtrans_and_manual_only_modes(): void
    {
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-ui-order-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-ui-order-01',
            ], 201),
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '201',
                'transaction_id' => 'VA-UI-POS-04',
                'expiry_time' => '2026-11-29 18:00:00',
                'va_numbers' => [
                    ['bank' => 'bni', 'va_number' => '99008877665544'],
                ],
            ], 200),
        ]);

        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $invoiceVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'KMR-TIPE-A')->firstOrFail();
        $posVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'WRG-GALON-19L')->firstOrFail();

        $order = app(OrderCreationService::class)->createOrder($rusunawa, $branch, OrderChannel::Invoice, [
            ['product_variant_id' => $invoiceVariant->getKey(), 'qty' => '1.00'],
        ]);

        $this->actingAs($rusunawaOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        /** OrderResource ViewOrder: generate Direct-to-Channel Snap payments for BYOG tenant without mode selection. */
        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])
            ->callAction('createMidtransPayment', data: [
                'channel_type' => 'snap',
                'amount' => '75000',
            ])
            ->assertHasNoActionErrors();

        $secondOrder = app(OrderCreationService::class)->createOrder($rusunawa, $branch, OrderChannel::Invoice, [
            ['product_variant_id' => $invoiceVariant->getKey(), 'qty' => '1.00'],
        ]);

        Livewire::test(ViewOrder::class, ['record' => $secondOrder->getKey()])
            ->callAction('createMidtransPayment', data: [
                'channel_type' => 'snap:bca_va',
                'amount' => '75000',
            ])
            ->assertHasNoActionErrors();

        $bcaSnapPayment = Payment::query()
            ->withoutGlobalScope('company')
            ->where('order_id', $secondOrder->getKey())
            ->where('payment_channel', 'bca_va')
            ->firstOrFail();

        $this->assertSame(MidtransPaymentMode::Snap, $bcaSnapPayment->payment_mode);
        $this->assertSame('snap-ui-order-01', $bcaSnapPayment->snap_token);

        /** PosCashierPage: checkout using BNI VA Midtrans and confirm VA panel renders without leaking server_key. */
        Filament::setCurrentPanel(Filament::getPanel('pos'));
        Filament::setTenant($rusunawa, isQuiet: true);
        Livewire::test(PosCashierPage::class)
            ->call('addToCart', $posVariant->getKey())
            ->set('paymentMethod', 'bni_va_midtrans')
            ->call('checkout')
            ->assertSet('cart', [])
            ->assertSee('Status Pembayaran Virtual Account Midtrans')
            ->assertSee('99008877665544')
            ->assertDontSee(self::TENANT_SERVER_KEY);

        $this->flushSession();

        /** Manual-only POS tenant must NOT expose online Midtrans options in PosCashierPage. */
        $tokoOwner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        CompanySetting::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->update([
            'payment_gateway_mode' => CompanyPaymentGatewayMode::ManualOnly,
        ]);

        $this->actingAs($tokoOwner);
        Filament::setCurrentPanel(Filament::getPanel('pos'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        $tokoPos = Livewire::test(PosCashierPage::class);
        $options = $tokoPos->instance()->paymentMethodOptions();
        $this->assertArrayNotHasKey('snap_midtrans', $options);
        $this->assertArrayNotHasKey('qris_midtrans', $options);
        $this->assertArrayHasKey(PaymentMethod::Cash->value, $options);
        $this->assertArrayHasKey(PaymentMethod::Transfer->value, $options);
    }

    /**
     * Ensure PosCashierPage & OrderResource Direct-to-Channel Snap dispatches open-midtrans-snap without leaking server_key.
     */
    public function test_pos_cashier_and_order_resource_support_direct_to_channel_snap_securely(): void
    {
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-direct-mandiri-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-direct-mandiri-01',
            ], 201),
        ]);

        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $posVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'WRG-GALON-19L')->firstOrFail();
        $invoiceVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'KMR-TIPE-A')->firstOrFail();

        $this->actingAs($rusunawaOwner);
        Filament::setCurrentPanel(Filament::getPanel('pos'));
        Filament::setTenant($rusunawa, isQuiet: true);

        /** Act 1: Select Mandiri VA Direct-to-Snap on PosCashierPage and checkout. */
        $posComponent = Livewire::test(PosCashierPage::class)
            ->assertSee('Pembayaran Online (Midtrans BYOG)')
            ->assertDontSee(self::TENANT_SERVER_KEY)
            ->call('addToCart', $posVariant->getKey())
            ->call('selectPaymentMethod', 'snap_midtrans:mandiri_va')
            ->call('checkout')
            ->assertDispatched('open-midtrans-snap', snapToken: 'snap-direct-mandiri-01')
            ->assertSet('cart', [])
            ->assertSee('Buka Ulang Modal Snap')
            ->assertDontSee(self::TENANT_SERVER_KEY);

        $selectorConfig = $posComponent->get('paymentSelectorConfig');
        $this->assertTrue($selectorConfig['has_online']);
        $this->assertSame('SB-Mid-client-demo-rusunawa-sejahtera', $selectorConfig['snap_client_key']);

        $posPayment = Payment::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->where('snap_token', 'snap-direct-mandiri-01')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('mandiri_va', $posPayment->payment_channel);

        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
            && $req['enabled_payments'] === ['echannel']
            && ($req['echannel']['bill_info1'] ?? null) === 'Payment:');

        /** Act 2: Verify OrderResource ViewOrder also supports snap:bca_va Direct-to-Channel Snap. */
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);
        $order = app(OrderCreationService::class)->createOrder($rusunawa, $branch, OrderChannel::Invoice, [
            ['product_variant_id' => $invoiceVariant->getKey(), 'qty' => '1.00'],
        ]);

        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])
            ->callAction('createMidtransPayment', data: [
                'channel_type' => 'snap:bca_va',
                'amount' => '50000',
            ])
            ->assertHasNoActionErrors();

        $this->assertTrue(
            Payment::query()
                ->withoutGlobalScope('company')
                ->where('order_id', $order->getKey())
                ->where('payment_channel', 'bca_va')
                ->exists(),
        );

        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
            && $req['enabled_payments'] === ['bca_va']);

        /** Act 3: Manual-only POS tenant must not display Midtrans channels or call Midtrans API. */
        $this->flushSession();
        Http::fake();

        $tokoOwner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        CompanySetting::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->update([
            'payment_gateway_mode' => CompanyPaymentGatewayMode::ManualOnly,
        ]);
        $tokoVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('sku', 'KOPI-ARB-250')->firstOrFail();

        $this->actingAs($tokoOwner);
        Filament::setCurrentPanel(Filament::getPanel('pos'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        $tokoPos = Livewire::test(PosCashierPage::class)
            ->assertDontSee('Pembayaran Online (Midtrans BYOG)')
            ->call('addToCart', $tokoVariant->getKey())
            ->call('selectPaymentMethod', 'snap_midtrans:qris')
            ->call('checkout');

        $this->assertFalse($tokoPos->get('paymentSelectorConfig')['has_online']);
        Http::assertNothingSent();
    }

    /**
     * Ensure PosCashierPage shows expiry countdown metadata, singleton Snap launcher, and cancels pending Midtrans orders.
     */
    public function test_pos_cashier_displays_countdown_expiry_and_cancels_pending_online_order(): void
    {
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-cancel-countdown-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-cancel-countdown-01',
            ], 201),
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response([
                'status_code' => '404',
                'status_message' => "Transaction doesn't exist.",
            ], 404),
            'https://api.sandbox.midtrans.com/v2/*/cancel' => Http::response(['status_code' => '200'], 200),
        ]);

        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'WRG-GALON-19L')->firstOrFail();

        CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->update([
                'midtrans_expiry_minutes' => 45,
                'timezone' => 'Asia/Jakarta',
            ]);

        $this->actingAs($rusunawaOwner);
        Filament::setCurrentPanel(Filament::getPanel('pos'));
        Filament::setTenant($rusunawa, isQuiet: true);

        $posComponent = Livewire::test(PosCashierPage::class)
            ->call('addToCart', $variant->getKey())
            ->call('selectPaymentMethod', 'snap_midtrans:qris')
            ->call('checkout')
            ->assertSee('Sisa Waktu Pembayaran')
            ->assertSee('Berlaku hingga')
            ->assertSee('Buka Ulang Modal Snap')
            ->assertSee('Batalkan Transaksi')
            ->assertSee('data-snap-token="snap-cancel-countdown-01"', false)
            ->assertSee('data-client-key="SB-Mid-client-demo-rusunawa-sejahtera"', false)
            ->assertSee('data-snap-js-url="https://app.sandbox.midtrans.com/snap/snap.js"', false)
            ->assertSee('x-on:click.prevent="reopenFromButton($el)"', false)
            ->assertSee('window.erpMidtransSnap', false)
            ->assertDontSee('@js(', false)
            ->assertDontSee(self::TENANT_SERVER_KEY);

        $pending = $posComponent->get('pendingQrisPayment');
        $this->assertIsArray($pending);
        $this->assertNotEmpty($pending['expires_at_iso']);
        $this->assertNotSame('-', $pending['expires_at_formatted']);
        $this->assertStringContainsString('WIB', $pending['expires_at_formatted']);
        $this->assertFalse($pending['is_expired']);

        $payment = Payment::query()->withoutGlobalScope('company')->findOrFail((int) $pending['payment_id']);
        $expectedWibLabel = $payment->expires_at?->copy()->timezone('Asia/Jakarta')->translatedFormat('d M Y, H:i T');
        $this->assertSame($expectedWibLabel, $pending['expires_at_formatted']);
        $posComponent->assertSee('Berlaku hingga '.$expectedWibLabel);

        $html = $posComponent->html();
        $this->assertMatchesRegularExpression('/<button[^>]*data-snap-token="snap-cancel-countdown-01"[^>]*type="button"[^>]*>|<button[^>]*type="button"[^>]*data-snap-token="snap-cancel-countdown-01"[^>]*>/', $html);
        $this->assertDoesNotMatchRegularExpression('/<button[^>]*data-snap-token="snap-cancel-countdown-01"[^>]*\sdisabled(?:=|\s|>)/', $html);

        $orderId = (int) $pending['order_id'];
        $paymentId = (int) $pending['payment_id'];

        /** Confirm checkQrisPaymentStatus keeps pending order open before deadline, then flags Kedaluwarsa once expired. */
        $posComponent->call('checkQrisPaymentStatus');
        $this->assertFalse($posComponent->get('pendingQrisPayment')['is_expired']);

        Payment::query()->withoutGlobalScope('company')->where('id', $paymentId)->update([
            'expires_at' => now()->subMinutes(5),
        ]);

        $posComponent->call('checkQrisPaymentStatus');
        $this->assertTrue($posComponent->get('pendingQrisPayment')['is_expired']);
        $this->assertSame('Kedaluwarsa', $posComponent->get('pendingQrisPayment')['status_label']);

        /** Cancel the pending transaction from PosCashierPage and confirm cleanup + DB cancellation. */
        $posComponent
            ->call('cancelPendingOnlinePayment')
            ->assertSet('pendingQrisPayment', null);

        $order = Order::query()->withoutGlobalScope('company')->findOrFail($orderId);
        $payment = Payment::query()->withoutGlobalScope('company')->findOrFail($paymentId);

        $this->assertSame(OrderStatus::Cancelled, $order->order_status);
        $this->assertSame(PaymentTransactionStatus::Failed, $payment->status);

        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === "https://api.sandbox.midtrans.com/v2/{$order->order_number}/cancel"
            && $req->method() === 'POST');
    }

    /**
     * Ensure PosCashierPage Cek Status and OrderResource Cek Status Midtrans actively sync settlement into Completed/Paid.
     */
    public function test_pos_cashier_check_status_and_order_resource_sync_midtrans_settlement(): void
    {
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-active-sync-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-active-sync-01',
            ], 201),
        ]);

        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'WRG-GALON-19L')->firstOrFail();

        $this->actingAs($rusunawaOwner);
        Filament::setCurrentPanel(Filament::getPanel('pos'));
        Filament::setTenant($rusunawa, isQuiet: true);

        $posComponent = Livewire::test(PosCashierPage::class)
            ->call('addToCart', $variant->getKey())
            ->call('selectPaymentMethod', 'snap_midtrans:qris')
            ->call('checkout')
            ->assertSee('Status Pembayaran Midtrans Snap');

        $pending = $posComponent->get('pendingQrisPayment');
        $posOrder = Order::query()->withoutGlobalScope('company')->findOrFail((int) $pending['order_id']);
        $this->assertSame(OrderStatus::Pending, $posOrder->order_status);
        $this->assertSame(PaymentStatus::Unpaid, $posOrder->payment_status);

        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            "https://api.sandbox.midtrans.com/v2/{$posOrder->order_number}/status" => Http::sequence()
                ->push([
                    'status_code' => '201',
                    'order_id' => $posOrder->order_number,
                    'gross_amount' => number_format((float) $posOrder->grand_total, 2, '.', ''),
                    'payment_type' => 'qris',
                    'transaction_status' => 'pending',
                ], 200)
                ->push([
                    'status_code' => '200',
                    'transaction_id' => 'MID-POS-SYNC-01',
                    'order_id' => $posOrder->order_number,
                    'gross_amount' => number_format((float) $posOrder->grand_total, 2, '.', ''),
                    'payment_type' => 'qris',
                    'transaction_status' => 'settlement',
                ], 200),
        ]);

        /** Step 1: Pending status keeps the Midtrans Snap status panel visible. */
        $posComponent
            ->call('checkQrisPaymentStatus')
            ->assertSee('Status Pembayaran Midtrans Snap');
        $this->assertNotNull($posComponent->get('pendingQrisPayment'));

        /** Step 2: Settlement status auto-hides the panel, resets cart/pending state, and notifies cashier. */
        $expectedFormattedTotal = 'Rp '.number_format((float) $posOrder->grand_total, 2, ',', '.');
        $posComponent
            ->call('checkQrisPaymentStatus')
            ->assertSet('pendingQrisPayment', null)
            ->assertSet('cart', [])
            ->assertDontSee('Status Pembayaran Midtrans Snap')
            ->assertNotified("Pembayaran order {$posOrder->order_number} sebesar {$expectedFormattedTotal} telah lunas.");

        $posOrder->refresh();
        $this->assertSame(OrderStatus::Completed, $posOrder->order_status);
        $this->assertSame(PaymentStatus::Paid, $posOrder->payment_status);

        /** Second order synced directly from OrderResource table & ViewOrder action. */
        $secondOrder = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $branch,
            channel: OrderChannel::Pos,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1.00']],
            initialStatus: OrderStatus::Pending,
        );

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-active-sync-02',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-active-sync-02',
            ], 201),
            "https://api.sandbox.midtrans.com/v2/{$secondOrder->order_number}/status" => Http::response([
                'status_code' => '200',
                'transaction_id' => 'MID-ORD-SYNC-02',
                'order_id' => $secondOrder->order_number,
                'gross_amount' => number_format((float) $secondOrder->grand_total, 2, '.', ''),
                'payment_type' => 'bank_transfer',
                'transaction_status' => 'settlement',
            ], 200),
        ]);

        app(MidtransPaymentGeneratorService::class)->generateSnapPayment($secondOrder, selectedChannel: MidtransCoreChannel::BcaVa);

        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        Livewire::test(ListOrders::class)
            ->assertActionVisible(TestAction::make('syncMidtransStatus')->table($secondOrder))
            ->callAction(TestAction::make('syncMidtransStatus')->table($secondOrder))
            ->assertHasNoActionErrors();

        $secondOrder->refresh();
        $this->assertSame(OrderStatus::Completed, $secondOrder->order_status);
        $this->assertSame(PaymentStatus::Paid, $secondOrder->payment_status);
    }
}
