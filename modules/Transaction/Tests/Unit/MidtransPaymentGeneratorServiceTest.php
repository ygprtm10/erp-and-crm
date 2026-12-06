<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Unit;

use App\Models\Company;
use Database\Seeders\DatabaseSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Modules\Accounting\Models\Journal;
use Modules\Core\Models\Branch;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\ProductVariant;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Services\PlatformPaymentSettingService;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\PaymentGatewayMode;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderLog;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Services\MidtransPaymentGeneratorService;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Tests\TestCase;

/**
 * Unit and integration tests verifying BYOG-only MidtransPaymentGeneratorService and Zero Fund Holding guarantees.
 */
class MidtransPaymentGeneratorServiceTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_SERVER_KEY = 'SB-Mid-server-platform-never-for-tenants';

    /**
     * Configure Platform Midtrans credentials (SaaS billing only) before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.midtrans.is_production' => false,
            'services.midtrans.server_key' => self::PLATFORM_SERVER_KEY,
            'services.midtrans.client_key' => 'SB-Mid-client-platform-gen',
            'services.midtrans.snap_sandbox_url' => 'https://app.sandbox.midtrans.com/snap/v1',
            'services.midtrans.core_sandbox_url' => 'https://api.sandbox.midtrans.com/v2',
        ]);
    }

    /**
     * Ensure MidtransPaymentGeneratorService NEVER uses Platform Server Key for manual_only tenants and uses tenant BYOG keys for own_midtrans.
     */
    public function test_never_uses_platform_server_key_for_tenant_orders_and_generates_for_own_midtrans_only(): void
    {
        /** Arrange enabled Platform DB settings alongside seeded CV Mandiri Jasa (manual_only) and Rusunawa Sejahtera (own_midtrans). */
        $this->seed(DatabaseSeeder::class);

        app(PlatformPaymentSettingService::class)->updateSettings([
            'is_enabled' => true,
            'environment' => 'sandbox',
            'merchant_id' => 'PLAT-ONLY-SUB',
            'client_key' => 'SB-Mid-client-platform-db',
            'server_key' => self::PLATFORM_SERVER_KEY,
        ]);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-rusunawa-001',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-rusunawa-001',
            ], 201),
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '201',
                'transaction_id' => 'MID-QRIS-RSN-001',
                'qr_string' => '00020101021226620014ID.CO.GOPAY.WWW0118936000000000000000',
                'expiry_time' => '2026-11-28 12:30:00',
                'actions' => [
                    ['name' => 'generate-qr-code', 'url' => 'https://api.sandbox.midtrans.com/v2/qris/MID-QRIS-RSN-001/qr-code'],
                ],
            ], 200),
        ]);

        $mandiriJasa = Company::query()->where('slug', 'cv-mandiri-jasa')->firstOrFail();
        $jasaBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $mandiriJasa->getKey())->firstOrFail();
        $jasaVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $mandiriJasa->getKey())->where('sku', 'JASA-IT-MTN')->firstOrFail();

        $jasaOrder = app(OrderCreationService::class)->createOrder(
            company: $mandiriJasa,
            branch: $jasaBranch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $jasaVariant->getKey(), 'qty' => '1.00']],
        );

        $generator = app(MidtransPaymentGeneratorService::class);

        /** Assert 1: CV Mandiri Jasa (manual_only) is NOT available and throws DomainException without ever calling Midtrans with Platform key. */
        $this->assertFalse($generator->isAvailableForCompany($mandiriJasa));

        try {
            $generator->generateSnapPayment($jasaOrder);
            $this->fail('Expected DomainException for manual_only tenant.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('own_midtrans', $exception->getMessage());
        }

        Http::assertNothingSent();

        /** Assert 2: Rusunawa Sejahtera (own_midtrans) generates Snap and QRIS strictly using its own server_key with zero platform fee. */
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $rusunawaBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $rusunawaVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'KMR-TIPE-A')->firstOrFail();

        $rusunawaOrder = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $rusunawaBranch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $rusunawaVariant->getKey(), 'qty' => '1.00']],
        );

        $this->assertTrue($generator->isAvailableForCompany($rusunawa));
        $rusunawaSnap = $generator->generateSnapPayment($rusunawaOrder, '150000.0000');
        $rusunawaQris = $generator->generateQrisPayment($rusunawaOrder, '200000.0000');

        $this->assertSame(PaymentGatewayMode::OwnMidtrans, $rusunawaSnap->gateway_mode);
        $this->assertSame('0.0000', $rusunawaSnap->platform_fee_amount);
        $this->assertSame('150000.0000', $rusunawaSnap->net_amount);

        $this->assertSame(PaymentGatewayMode::OwnMidtrans, $rusunawaQris->gateway_mode);
        $this->assertSame(PaymentMethod::Qris, $rusunawaQris->payment_method);
        $this->assertSame('0.0000', $rusunawaQris->platform_fee_amount);
        $this->assertSame('200000.0000', $rusunawaQris->net_amount);
        $this->assertSame('MID-QRIS-RSN-001', $rusunawaQris->gateway_reference);

        $expectedTenantAuth = 'Basic '.base64_encode('SB-Mid-server-demo-rusunawa-sejahtera:');
        $unexpectedPlatformAuth = 'Basic '.base64_encode(self::PLATFORM_SERVER_KEY.':');

        Http::assertSent(static fn (HttpClientRequest $req): bool => str_contains($req->url(), '/snap/v1/transactions')
            && $req->hasHeader('Authorization', $expectedTenantAuth));
        Http::assertSent(static fn (HttpClientRequest $req): bool => str_contains($req->url(), '/v2/charge')
            && $req->hasHeader('Authorization', $expectedTenantAuth));
        Http::assertNotSent(static fn (HttpClientRequest $req): bool => $req->hasHeader('Authorization', $unexpectedPlatformAuth));

        /** Assert 3: Clear Rusunawa Sejahtera server_key and confirm DomainException is thrown (never falls back to Platform key). */
        CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->update(['midtrans_server_key' => null]);

        $this->expectException(DomainException::class);
        $generator->generateSnapPayment($rusunawaOrder);
    }

    /**
     * Ensure BYOG QRIS pending payment settles via tenant handleMidtransWebhook, triggers OrderPaid, deducts stock, and posts journal.
     */
    public function test_byog_qris_generation_to_settlement_webhook_triggers_order_paid_side_effects(): void
    {
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '201',
                'transaction_id' => 'QRIS-E2E-TX-901',
                'qr_string' => '00020101021226620014ID.CO.QRIS.TEST',
                'expiry_time' => '2026-11-28 13:00:00',
            ], 200),
        ]);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'WRG-GALON-19L')->firstOrFail();

        $stockBefore = InventoryStock::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('product_variant_id', $variant->getKey())->firstOrFail();
        $initialQty = $stockBefore->quantity;

        $order = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $branch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '2.00']],
        );

        /** Step 1: Generate pending BYOG QRIS charge. */
        $pendingPayment = app(MidtransPaymentGeneratorService::class)->generateQrisPayment($order);

        $this->assertSame(PaymentTransactionStatus::Pending, $pendingPayment->status);
        $this->assertSame(PaymentGatewayMode::OwnMidtrans, $pendingPayment->gateway_mode);
        $this->assertSame('QRIS-E2E-TX-901', $pendingPayment->gateway_reference);
        $this->assertSame('0.0000', $pendingPayment->platform_fee_amount);

        /** Step 2: Simulate tenant Midtrans settlement webhook. */
        $tenantKey = 'SB-Mid-server-demo-rusunawa-sejahtera';
        $gross = number_format((float) $order->grand_total, 2, '.', '');
        $settledPayment = app(OrderPaymentService::class)->handleMidtransWebhook([
            'order_id' => $order->order_number,
            'status_code' => '200',
            'gross_amount' => $gross,
            'transaction_status' => 'settlement',
            'payment_type' => 'qris',
            'transaction_id' => 'QRIS-E2E-TX-901',
            'signature_key' => hash('sha512', $order->order_number.'200'.$gross.$tenantKey),
        ], $rusunawa);

        $this->assertSame($pendingPayment->getKey(), $settledPayment->getKey());
        $this->assertSame(PaymentTransactionStatus::Paid, $settledPayment->status);
        $this->assertSame(PaymentStatus::Paid, $order->refresh()->payment_status);
        $this->assertSame(1, Payment::query()->withoutGlobalScope('company')->where('order_id', $order->getKey())->count());

        $expectedQty = bcsub((string) $initialQty, '2.00', 2);
        $this->assertSame($expectedQty, $stockBefore->refresh()->quantity);

        $journal = Journal::query()->withoutGlobalScope('company')->where('reference_type', Order::class)->where('reference_id', $order->getKey())->first();
        $this->assertInstanceOf(Journal::class, $journal);
        $this->assertSame(1, OrderLog::query()->withoutGlobalScope('company')->where('order_id', $order->getKey())->where('event', 'midtrans_qris_generated')->count());
    }

    /**
     * Ensure Direct-to-Channel Snap sends single enabled_payments codes and echannel bill details for Mandiri VA.
     */
    public function test_direct_to_channel_snap_sends_single_enabled_payments_and_mandiri_echannel_payload(): void
    {
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-direct-001',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-direct-001',
            ], 201),
        ]);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $rusunawaBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $rusunawaVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'KMR-TIPE-A')->firstOrFail();

        $order = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $rusunawaBranch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $rusunawaVariant->getKey(), 'qty' => '1.00']],
        );

        $generator = app(MidtransPaymentGeneratorService::class);

        /** Act 1: Generate Snap payment locked to QRIS (other_qris). */
        $qrisSnap = $generator->generateSnapPayment($order, '50000.0000', MidtransCoreChannel::Qris);
        $this->assertSame('qris', $qrisSnap->payment_channel);

        /** Act 2: Generate Snap payment locked to Mandiri VA (echannel + bill_info) on a fresh order. */
        $mandiriOrder = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $rusunawaBranch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $rusunawaVariant->getKey(), 'qty' => '1.00']],
        );
        $mandiriSnap = $generator->generateSnapPayment($mandiriOrder, '50000.0000', MidtransCoreChannel::MandiriVa);
        $this->assertSame('mandiri_va', $mandiriSnap->payment_channel);

        /** Act 3: Generate Snap payment locked to BCA VA (bca_va) on a fresh order. */
        $bcaOrder = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $rusunawaBranch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $rusunawaVariant->getKey(), 'qty' => '1.00']],
        );
        $bcaSnap = $generator->generateSnapPayment($bcaOrder, '50000.0000', MidtransCoreChannel::BcaVa);
        $this->assertSame('bca_va', $bcaSnap->payment_channel);

        Http::assertSent(static fn (HttpClientRequest $req): bool => $req['enabled_payments'] === ['other_qris']);
        Http::assertSent(static fn (HttpClientRequest $req): bool => $req['enabled_payments'] === ['echannel']
            && ($req['echannel']['bill_info1'] ?? null) === 'Payment:'
            && ($req['echannel']['bill_info2'] ?? null) === $mandiriOrder->order_number);
        Http::assertSent(static fn (HttpClientRequest $req): bool => $req['enabled_payments'] === ['bca_va']);

        /** Assert disabled channel is rejected without hitting Midtrans API. */
        $disabledOrder = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $rusunawaBranch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $rusunawaVariant->getKey(), 'qty' => '1.00']],
        );
        CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->update(['midtrans_enabled_core_channels' => [MidtransCoreChannel::Qris->value]]);

        $this->expectException(DomainException::class);
        $generator->generateSnapPayment($disabledOrder, '10000.0000', MidtransCoreChannel::BcaVa);
    }

    /**
     * Ensure generateSnapPayment blocks creating -P2 while an unexpired pending BYOG payment is still active.
     */
    public function test_generate_snap_payment_prevents_duplicate_p2_while_active_pending_payment_is_unexpired(): void
    {
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::sequence()
                ->push([
                    'token' => 'snap-p1-token',
                    'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-p1-token',
                ], 201)
                ->push([
                    'token' => 'snap-p2-token',
                    'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-p2-token',
                ], 201),
            'https://api.sandbox.midtrans.com/v2/*/cancel' => Http::response(['status_code' => '200'], 200),
        ]);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $rusunawaBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $rusunawaVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'KMR-TIPE-A')->firstOrFail();

        $order = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $rusunawaBranch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $rusunawaVariant->getKey(), 'qty' => '1.00']],
        );

        $generator = app(MidtransPaymentGeneratorService::class);
        $firstAttempt = $generator->generateSnapPayment($order, selectedChannel: MidtransCoreChannel::BcaVa);

        $this->assertSame($order->order_number, $firstAttempt->gateway_reference);

        /** Attempting to generate a second Snap payment while -P1 is still unexpired pending MUST throw DomainException. */
        try {
            $generator->generateSnapPayment($order, selectedChannel: MidtransCoreChannel::Qris);
            $this->fail('Expected DomainException blocking duplicate pending Snap payment.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('Masih terdapat pembayaran Midtrans aktif', $exception->getMessage());
        }

        $this->assertSame(1, Payment::query()->withoutGlobalScope('company')->where('order_id', $order->getKey())->count());

        /** After cancelling -P1, customer CAN generate -P2 cleanly with the new payment channel. */
        app(OrderPaymentService::class)->cancelPendingMidtransPayment($firstAttempt, 'Ganti metode ke QRIS');
        $secondAttempt = $generator->generateSnapPayment($order, selectedChannel: MidtransCoreChannel::Qris);

        $this->assertSame("{$order->order_number}-P2", $secondAttempt->gateway_reference);
        $this->assertSame(PaymentTransactionStatus::Failed, $firstAttempt->refresh()->status);
        $this->assertSame(PaymentTransactionStatus::Pending, $secondAttempt->status);
    }

    /**
     * Ensure generateSnapPayment sends tenant expiry configuration to Midtrans and persists expires_at timestamp.
     */
    public function test_snap_payment_sends_expiry_payload_and_persists_expires_at(): void
    {
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-expiry-token-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-expiry-token-01',
            ], 201),
        ]);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $rusunawaBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $rusunawaVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'KMR-TIPE-A')->firstOrFail();

        CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->update(['midtrans_expiry_minutes' => 30]);

        $order = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $rusunawaBranch,
            channel: OrderChannel::Pos,
            items: [['product_variant_id' => $rusunawaVariant->getKey(), 'qty' => '1.00']],
        );

        $payment = app(MidtransPaymentGeneratorService::class)->generateSnapPayment(
            order: $order,
            selectedChannel: MidtransCoreChannel::Qris,
        );

        $this->assertNotNull($payment->expires_at);
        $minutesUntilExpiry = now()->diffInMinutes($payment->expires_at, false);
        $this->assertGreaterThanOrEqual(28, $minutesUntilExpiry);
        $this->assertLessThanOrEqual(31, $minutesUntilExpiry);

        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
            && ($req['expiry']['unit'] ?? null) === 'minutes'
            && ($req['expiry']['duration'] ?? null) === 30
            && is_string($req['expiry']['start_time'] ?? null)
            && $req['expiry']['start_time'] !== '');
    }
}
