<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Unit;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Modules\Accounting\Actions\SeedDefaultAccountsAction;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Core\Enums\CategoryType;
use Modules\Core\Enums\DiscountType;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Category;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\Voucher;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Enums\PaymentGatewayMode as CompanyGatewayMode;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Platform\Models\CompanySetting;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentGatewayMode;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Events\OrderPaid;
use Modules\Transaction\Exceptions\InvalidMidtransSignatureException;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderLog;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Tests\TestCase;

/**
 * Unit tests verifying manual settlement, manual payment proof verification, BYOG Midtrans webhooks, and tenant isolation.
 */
class OrderPaymentServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure partial manual payments accumulate via bcmath and dispatch OrderPaid once upon full payment.
     */
    public function test_records_partial_manual_payments_and_dispatches_order_paid_once_when_settled(): void
    {
        /** Arrange an order totaling 150,000.0000 with OrderPaid event faked. */
        Event::fake([OrderPaid::class]);

        $company = Company::factory()->create();
        $order = $this->createSampleOrder($company, '150000.0000');
        $paymentService = app(OrderPaymentService::class);

        /** Act 1: Pay 50,000.0000 -> partial, no OrderPaid dispatched yet. */
        $payment1 = $paymentService->recordManualPayment($order, PaymentMethod::Cash, '50000.0000');

        $this->assertSame(PaymentTransactionStatus::Paid, $payment1->status);
        $this->assertSame(PaymentStatus::Partial, $order->refresh()->payment_status);
        Event::assertNotDispatched(OrderPaid::class);

        /** Attempt overpayment beyond remaining 100,000.0000 -> rejected. */
        try {
            $paymentService->recordManualPayment($order, PaymentMethod::Cash, '120000.0000');
            $this->fail('Expected DomainException on overpayment.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('exceeds the remaining', $exception->getMessage());
        }

        /** Act 2: Pay remaining 100,000.0000 -> paid, OrderPaid dispatched once. */
        $paymentService->recordManualPayment($order, PaymentMethod::Transfer, '100000.0000');

        $this->assertSame(PaymentStatus::Paid, $order->refresh()->payment_status);
        Event::assertDispatchedTimes(OrderPaid::class, 1);
    }

    /**
     * Ensure submitting manual payment proof sets waiting_verification without settling order or dispatching OrderPaid.
     */
    public function test_submit_manual_payment_proof_creates_waiting_verification_without_settling_order(): void
    {
        Event::fake([OrderPaid::class]);

        $company = Company::factory()->create();
        $accounts = app(SeedDefaultAccountsAction::class)->execute($company)->keyBy('code');
        /** @var Account $bankLedger */
        $bankLedger = $accounts->get('1102');

        $qrisMethod = CompanyBankAccount::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'type' => ManualPaymentMethodType::QrisStatic,
            'label' => 'QRIS Kasir',
            'account_holder' => 'Toko Uji',
            'qris_image_path' => 'tenant-qris/qris.png',
            'accounting_account_id' => $bankLedger->getKey(),
            'is_active' => true,
        ]);

        $order = $this->createSampleOrder($company, '125000.0000');
        $service = app(OrderPaymentService::class);

        $payment = $service->submitManualPaymentProof(
            order: $order,
            manualPaymentMethodId: (int) $qrisMethod->getKey(),
            amount: '125000.0000',
            proofImagePath: 'payment-proofs/bukti-qris.jpg',
            senderName: 'Siti Aminah',
            senderNote: 'Sudah scan QRIS',
        );

        $this->assertSame(PaymentGatewayMode::Manual, $payment->gateway_mode);
        $this->assertSame(PaymentMethod::Qris, $payment->payment_method);
        $this->assertSame(PaymentTransactionStatus::WaitingVerification, $payment->status);
        $this->assertSame($qrisMethod->getKey(), $payment->company_bank_account_id);
        $this->assertSame($bankLedger->getKey(), $payment->account_id);
        $this->assertSame('payment-proofs/bukti-qris.jpg', $payment->proof_image_path);
        $this->assertSame('Siti Aminah', $payment->sender_name);
        $this->assertSame('Sudah scan QRIS', $payment->sender_note);
        $this->assertNotNull($payment->proof_uploaded_at);
        $this->assertNull($payment->paid_at);

        $this->assertSame(PaymentStatus::Unpaid, $order->refresh()->payment_status);
        $this->assertTrue(OrderLog::query()->withoutGlobalScope('company')->where('order_id', $order->getKey())->where('event', 'manual_payment_proof_submitted')->exists());
        Event::assertNotDispatched(OrderPaid::class);
    }

    /**
     * Ensure approveManualPayment settles order, dispatches OrderPaid once, and blocks double approval idempotently.
     */
    public function test_approve_manual_payment_settles_order_dispatches_event_and_prevents_double_approval(): void
    {
        Event::fake([OrderPaid::class]);

        $company = Company::factory()->create();
        $verifier = User::factory()->create();
        $accounts = app(SeedDefaultAccountsAction::class)->execute($company)->keyBy('code');
        $bankLedger = $accounts->get('1102');
        $cashLedger = $accounts->get('1101');

        $bankMethod = CompanyBankAccount::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'type' => ManualPaymentMethodType::BankTransfer,
            'label' => 'BCA Utama',
            'bank_name' => 'BCA',
            'account_number' => '123456',
            'account_holder' => 'Owner',
            'accounting_account_id' => $bankLedger->getKey(),
            'is_active' => true,
        ]);

        $order = $this->createSampleOrder($company, '180000.0000');
        $service = app(OrderPaymentService::class);

        $submitted = $service->submitManualPaymentProof(
            order: $order,
            manualPaymentMethodId: (int) $bankMethod->getKey(),
            amount: '180000.0000',
            proofImagePath: 'payment-proofs/bca-01.jpg',
        );

        $approved = $service->approveManualPayment($submitted, $verifier, (int) $cashLedger->getKey());

        $this->assertSame(PaymentTransactionStatus::Paid, $approved->status);
        $this->assertSame($verifier->getKey(), $approved->verified_by);
        $this->assertNotNull($approved->verified_at);
        $this->assertNotNull($approved->paid_at);
        $this->assertSame($cashLedger->getKey(), $approved->account_id);
        $this->assertSame(PaymentStatus::Paid, $order->refresh()->payment_status);
        $this->assertTrue(OrderLog::query()->withoutGlobalScope('company')->where('order_id', $order->getKey())->where('event', 'manual_payment_approved')->exists());
        Event::assertDispatchedTimes(OrderPaid::class, 1);

        /** Second approval attempt MUST fail cleanly without dispatching OrderPaid again. */
        $this->expectException(DomainException::class);
        $service->approveManualPayment($approved, $verifier);
    }

    /**
     * Ensure rejectManualPayment marks rejected with reason, preserves unpaid order, and allows resubmission.
     */
    public function test_reject_manual_payment_stores_reason_and_allows_customer_resubmission(): void
    {
        Event::fake([OrderPaid::class]);

        $company = Company::factory()->create();
        $verifier = User::factory()->create();
        $bankMethod = CompanyBankAccount::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'type' => ManualPaymentMethodType::BankTransfer,
            'label' => 'BRI Utama',
            'bank_name' => 'BRI',
            'account_number' => '999888',
            'account_holder' => 'Owner',
            'is_active' => true,
        ]);

        $order = $this->createSampleOrder($company, '90000.0000');
        $service = app(OrderPaymentService::class);

        $firstAttempt = $service->submitManualPaymentProof(
            order: $order,
            manualPaymentMethodId: (int) $bankMethod->getKey(),
            amount: '90000.0000',
            proofImagePath: 'payment-proofs/blurry.jpg',
        );

        /** Blank rejection reason must be rejected. */
        try {
            $service->rejectManualPayment($firstAttempt, $verifier, '   ');
            $this->fail('Expected InvalidArgumentException for empty rejection reason.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('reason is required', $exception->getMessage());
        }

        $rejected = $service->rejectManualPayment($firstAttempt, $verifier, 'Bukti transfer buram dan nominal tidak terbaca');

        $this->assertSame(PaymentTransactionStatus::Rejected, $rejected->status);
        $this->assertSame('Bukti transfer buram dan nominal tidak terbaca', $rejected->rejection_reason);
        $this->assertSame($verifier->getKey(), $rejected->verified_by);
        $this->assertNotNull($rejected->verified_at);
        $this->assertSame(PaymentStatus::Unpaid, $order->refresh()->payment_status);
        Event::assertNotDispatched(OrderPaid::class);

        /** Customer resubmits a clear proof and tenant approves it. */
        $secondAttempt = $service->submitManualPaymentProof(
            order: $order,
            manualPaymentMethodId: (int) $bankMethod->getKey(),
            amount: '90000.0000',
            proofImagePath: 'payment-proofs/clear.jpg',
            senderName: 'Budi',
        );

        $approved = $service->approveManualPayment($secondAttempt, $verifier);
        $this->assertSame(PaymentTransactionStatus::Paid, $approved->status);
        $this->assertSame(PaymentStatus::Paid, $order->refresh()->payment_status);
        Event::assertDispatchedTimes(OrderPaid::class, 1);
    }

    /**
     * Ensure cross-tenant manual payment methods, inactive methods, and cross-tenant account overrides are blocked.
     */
    public function test_enforces_cross_tenant_isolation_and_active_method_checks(): void
    {
        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();
        $verifier = User::factory()->create();

        $inactiveMethodA = CompanyBankAccount::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyA->getKey(),
            'type' => ManualPaymentMethodType::BankTransfer,
            'label' => 'Rekening Nonaktif',
            'bank_name' => 'BCA',
            'account_number' => '111',
            'account_holder' => 'A',
            'is_active' => false,
        ]);

        $methodB = CompanyBankAccount::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyB->getKey(),
            'type' => ManualPaymentMethodType::BankTransfer,
            'label' => 'Rekening B',
            'bank_name' => 'BNI',
            'account_number' => '222',
            'account_holder' => 'B',
            'is_active' => true,
        ]);

        $methodA = CompanyBankAccount::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyA->getKey(),
            'type' => ManualPaymentMethodType::BankTransfer,
            'label' => 'Rekening A Aktif',
            'bank_name' => 'BCA',
            'account_number' => '333',
            'account_holder' => 'A',
            'is_active' => true,
        ]);

        $accountsB = app(SeedDefaultAccountsAction::class)->execute($companyB)->keyBy('code');
        $bankB = $accountsB->get('1102');

        $orderA = $this->createSampleOrder($companyA, '100000.0000');
        $service = app(OrderPaymentService::class);

        try {
            $service->submitManualPaymentProof($orderA, (int) $methodB->getKey(), '100000.0000', 'proof.jpg');
            $this->fail('Expected InvalidArgumentException for cross-tenant manual payment method.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('does not belong', $exception->getMessage());
        }

        try {
            $service->submitManualPaymentProof($orderA, (int) $inactiveMethodA->getKey(), '100000.0000', 'proof.jpg');
            $this->fail('Expected DomainException for inactive manual payment method.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('inactive', $exception->getMessage());
        }

        $waitingPayment = $service->submitManualPaymentProof($orderA, (int) $methodA->getKey(), '100000.0000', 'proof.jpg');

        $this->expectException(InvalidArgumentException::class);
        $service->approveManualPayment($waitingPayment, $verifier, (int) $bankB->getKey());
    }

    /**
     * Ensure OwnMidtrans webhook verifies against the tenant's encrypted server key and is idempotent.
     */
    public function test_verifies_own_midtrans_webhook_using_tenant_server_key_idempotently(): void
    {
        /** Arrange an OwnMidtrans tenant and order. */
        Event::fake([OrderPaid::class]);

        $tenantServerKey = 'SB-Mid-server-tenant-unique';
        $company = Company::factory()->create();
        CompanySetting::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'payment_gateway_mode' => CompanyGatewayMode::OwnMidtrans,
            'midtrans_is_production' => false,
            'midtrans_merchant_id' => 'M-TENANT-01',
            'midtrans_server_key' => $tenantServerKey,
            'midtrans_client_key' => 'SB-Mid-client-tenant-unique',
        ]);
        $order = $this->createSampleOrder($company, '200000.0000');

        $payload = [
            'order_id' => $order->order_number,
            'status_code' => '200',
            'gross_amount' => '200000.00',
            'transaction_status' => 'capture',
            'fraud_status' => 'accept',
            'payment_type' => 'bank_transfer',
            'transaction_id' => 'MID-OWN-99',
            'gateway_fee_amount' => '4000.0000',
            'signature_key' => hash('sha512', $order->order_number.'200'.'200000.00'.$tenantServerKey),
        ];

        $service = app(OrderPaymentService::class);
        $first = $service->handleMidtransWebhook($payload, $company);
        $second = $service->handleMidtransWebhook($payload, $company);

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertSame(PaymentGatewayMode::OwnMidtrans, $first->gateway_mode);
        $this->assertSame(PaymentMethod::Va, $first->payment_method);
        $this->assertSame('0.0000', $first->platform_fee_amount);
        $this->assertSame('196000.0000', $first->net_amount);
        $this->assertSame(PaymentStatus::Paid, $order->refresh()->payment_status);
        $this->assertSame(2, OrderLog::query()->withoutGlobalScope('company')->where('order_id', $order->getKey())->where('event', 'midtrans_webhook_received')->count());
        Event::assertDispatchedTimes(OrderPaid::class, 1);
    }

    /**
     * Ensure forged signatures, unscoped calls, and manual_only tenants never authenticate via Platform Server Key.
     */
    public function test_rejects_forged_signature_unscoped_calls_and_manual_only_tenants(): void
    {
        $platformKey = 'SB-Mid-server-platform-never-used';
        config([
            'services.midtrans.server_key' => $platformKey,
            'services.midtrans.client_key' => 'SB-Mid-client-platform',
        ]);

        $company = Company::factory()->create();
        CompanySetting::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'payment_gateway_mode' => CompanyGatewayMode::ManualOnly,
        ]);
        $order = $this->createSampleOrder($company, '100000.0000');

        $payload = [
            'order_id' => $order->order_number,
            'status_code' => '200',
            'gross_amount' => '100000.00',
            'transaction_status' => 'settlement',
            'signature_key' => hash('sha512', $order->order_number.'200'.'100000.00'.$platformKey),
        ];

        $service = app(OrderPaymentService::class);

        try {
            $service->handleMidtransWebhook($payload, null);
            $this->fail('Expected InvalidMidtransSignatureException for unscoped webhook call.');
        } catch (InvalidMidtransSignatureException $exception) {
            $this->assertStringContainsString('scoped tenant company', $exception->getMessage());
        }

        $this->expectException(InvalidMidtransSignatureException::class);
        $service->handleMidtransWebhook($payload, $company);
    }

    /**
     * Ensure cancelPendingOnlineOrder cancels Midtrans pending payments, restores voucher quota, logs event, and blocks paid orders.
     */
    public function test_cancel_pending_online_order_cancels_midtrans_restores_voucher_and_rejects_paid_orders(): void
    {
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/cancel' => Http::response(['status_code' => '200'], 200),
        ]);

        $company = Company::factory()->create();
        CompanySetting::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'payment_gateway_mode' => CompanyGatewayMode::OwnMidtrans,
            'midtrans_is_production' => false,
            'midtrans_server_key' => 'SB-Mid-server-cancel-test',
            'midtrans_client_key' => 'SB-Mid-client-cancel-test',
        ]);

        $branch = Branch::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => 'MAIN-C',
            'name' => 'Main Cancel Branch',
            'is_main' => true,
        ]);
        $category = Category::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'name' => 'General Cancel',
            'type' => CategoryType::Product,
        ]);
        $product = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'category_id' => $category->getKey(),
            'name' => 'Cancel Item',
            'slug' => 'cancel-item-'.$company->getKey(),
            'type' => ProductType::Goods,
            'track_stock' => false,
        ]);
        $variant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_id' => $product->getKey(),
            'name' => 'Default',
            'sku' => 'CNL-'.$company->getKey(),
            'unit' => ProductUnit::Pcs,
            'cost_price' => '10000.0000',
            'selling_price' => '100000.0000',
            'is_active' => true,
        ]);
        $voucher = Voucher::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => 'BATAL10',
            'discount_type' => DiscountType::Fixed,
            'discount_value' => '10000.0000',
            'min_order_amount' => '50000.0000',
            'quota' => 5,
            'used_count' => 0,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
        ]);

        $order = app(OrderCreationService::class)->createOrder(
            company: $company,
            branch: $branch,
            channel: OrderChannel::Pos,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1.00']],
            voucherCode: 'BATAL10',
        );

        $this->assertSame(1, $voucher->refresh()->used_count);

        $pendingPayment = Payment::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'order_id' => $order->getKey(),
            'payment_method' => PaymentMethod::Qris,
            'gateway_mode' => PaymentGatewayMode::OwnMidtrans,
            'gateway_reference' => $order->order_number,
            'amount' => $order->grand_total,
            'gateway_fee_amount' => '0.0000',
            'platform_fee_amount' => '0.0000',
            'net_amount' => $order->grand_total,
            'status' => PaymentTransactionStatus::Pending,
        ]);

        $service = app(OrderPaymentService::class);
        $cancelledOrder = $service->cancelPendingOnlineOrder($order, null, 'Kasir membatalkan');

        $this->assertSame(OrderStatus::Cancelled, $cancelledOrder->order_status);
        $this->assertSame(PaymentTransactionStatus::Failed, $pendingPayment->refresh()->status);
        $this->assertSame(0, $voucher->refresh()->used_count);
        $this->assertSame(1, OrderLog::query()->withoutGlobalScope('company')->where('order_id', $order->getKey())->where('event', 'order_cancelled_by_cashier')->count());

        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === "https://api.sandbox.midtrans.com/v2/{$order->order_number}/cancel"
            && $req->method() === 'POST');

        /** Paid orders cannot be cancelled. */
        $paidOrder = $this->createSampleOrder($company, '50000.0000');
        $service->recordManualPayment($paidOrder, PaymentMethod::Cash, '50000.0000');

        $this->expectException(DomainException::class);
        $service->cancelPendingOnlineOrder($paidOrder->refresh());
    }

    /**
     * Ensure active sync queries Midtrans Status API with tenant BYOG key, completes POS orders, stays idempotent, and handles 404/expire/401.
     */
    public function test_sync_payment_status_from_midtrans_settles_pos_order_is_idempotent_handles_404_expire_and_uses_tenant_key(): void
    {
        $this->seed(DatabaseSeeder::class);

        config([
            'services.midtrans.server_key' => 'SB-Mid-server-platform-forbidden',
            'services.midtrans.client_key' => 'SB-Mid-client-platform',
        ]);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'WRG-GALON-19L')->firstOrFail();
        $stockBefore = InventoryStock::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('product_variant_id', $variant->getKey())->firstOrFail();
        $initialQty = $stockBefore->quantity;

        $posOrder = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $branch,
            channel: OrderChannel::Pos,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '2.00']],
        );

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-sync-test-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-sync-test-01',
            ], 201),
        ]);

        $generator = app(\Modules\Transaction\Services\MidtransPaymentGeneratorService::class);
        $pendingPayment = $generator->generateSnapPayment($posOrder, selectedChannel: \Modules\Platform\Enums\MidtransCoreChannel::Qris);

        $service = app(OrderPaymentService::class);
        $tenantAuthHeader = 'Basic '.base64_encode('SB-Mid-server-demo-rusunawa-sejahtera:');
        $gross = number_format((float) $posOrder->grand_total, 2, '.', '');

        /** Reset Http factory so Case 1 (404) and Case 2 (200 settlement) sequence runs deterministically. */
        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            "https://api.sandbox.midtrans.com/v2/{$pendingPayment->gateway_reference}/status" => Http::sequence()
                ->push([
                    'status_code' => '404',
                    'status_message' => "Transaction doesn't exist.",
                ], 404)
                ->push([
                    'status_code' => '200',
                    'transaction_id' => 'MID-SYNC-SETTLED-01',
                    'order_id' => $pendingPayment->gateway_reference,
                    'gross_amount' => $gross,
                    'payment_type' => 'qris',
                    'transaction_status' => 'settlement',
                ], 200),
        ]);

        /** Case 1: Midtrans returns HTTP 404 (method not selected yet) -> remains pending cleanly. */
        $after404 = $service->syncPaymentStatusFromMidtrans($pendingPayment);
        $this->assertSame(PaymentTransactionStatus::Pending, $after404->status);
        $this->assertSame(PaymentStatus::Unpaid, $posOrder->refresh()->payment_status);

        /** Case 2: Midtrans returns settlement -> settles payment, completes POS order, deducts stock, posts 1 journal. */
        $settled = $service->syncPaymentStatusFromMidtrans($pendingPayment);

        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === "https://api.sandbox.midtrans.com/v2/{$posOrder->order_number}/status"
            && $req->header('Authorization')[0] === $tenantAuthHeader);

        $this->assertSame(PaymentTransactionStatus::Paid, $settled->status);
        $this->assertSame('MID-SYNC-SETTLED-01', $settled->gateway_reference);
        $this->assertSame(PaymentStatus::Paid, $posOrder->refresh()->payment_status);
        $this->assertSame(OrderStatus::Completed, $posOrder->order_status);
        $this->assertSame(bcsub((string) $initialQty, '2.00', 2), $stockBefore->refresh()->quantity);
        $this->assertSame(1, Journal::query()->withoutGlobalScope('company')->where('reference_type', Order::class)->where('reference_id', $posOrder->getKey())->count());

        /** Case 3: Second sync call on already paid payment is idempotent and sends zero HTTP requests. */
        $recordedBeforeSecondSync = count(Http::recorded());
        $secondSync = $service->syncPaymentStatusFromMidtrans($settled);
        $this->assertSame($settled->getKey(), $secondSync->getKey());
        $this->assertCount($recordedBeforeSecondSync, Http::recorded());
        $this->assertSame(bcsub((string) $initialQty, '2.00', 2), $stockBefore->refresh()->quantity);
        $this->assertSame(1, Journal::query()->withoutGlobalScope('company')->where('reference_type', Order::class)->where('reference_id', $posOrder->getKey())->count());

        /** Case 4: Non-POS channel (Invoice) stays Pending order_status when settled until explicitly completed. */
        $invoiceOrder = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $branch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1.00']],
            initialStatus: OrderStatus::Pending,
        );

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-inv-sync-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-inv-sync-01',
            ], 201),
            "https://api.sandbox.midtrans.com/v2/{$invoiceOrder->order_number}/status" => Http::response([
                'status_code' => '200',
                'transaction_id' => 'MID-INV-SETTLED-02',
                'order_id' => $invoiceOrder->order_number,
                'gross_amount' => number_format((float) $invoiceOrder->grand_total, 2, '.', ''),
                'payment_type' => 'qris',
                'transaction_status' => 'settlement',
            ], 200),
        ]);

        $invoicePayment = $generator->generateSnapPayment($invoiceOrder, selectedChannel: \Modules\Platform\Enums\MidtransCoreChannel::Qris);
        $service->syncPaymentStatusFromMidtrans($invoicePayment);
        $this->assertSame(PaymentStatus::Paid, $invoiceOrder->refresh()->payment_status);
        $this->assertSame(OrderStatus::Pending, $invoiceOrder->order_status);

        /** Case 5: Expire response updates payment to Failed, and 401 throws DomainException. */
        $expireOrder = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $branch,
            channel: OrderChannel::Pos,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1.00']],
        );

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-exp-sync-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-exp-sync-01',
            ], 201),
            "https://api.sandbox.midtrans.com/v2/{$expireOrder->order_number}/status" => Http::response([
                'status_code' => '407',
                'order_id' => $expireOrder->order_number,
                'gross_amount' => number_format((float) $expireOrder->grand_total, 2, '.', ''),
                'transaction_status' => 'expire',
            ], 200),
        ]);

        $expirePayment = $generator->generateSnapPayment($expireOrder, selectedChannel: \Modules\Platform\Enums\MidtransCoreChannel::Qris);
        $failedPayment = $service->syncPaymentStatusFromMidtrans($expirePayment);
        $this->assertSame(PaymentTransactionStatus::Failed, $failedPayment->status);

        $authOrder = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $branch,
            channel: OrderChannel::Pos,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1.00']],
        );

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-auth-err-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-auth-err-01',
            ], 201),
            "https://api.sandbox.midtrans.com/v2/{$authOrder->order_number}/status" => Http::response(['status_message' => 'Unauthorized'], 401),
        ]);

        $authPayment = $generator->generateSnapPayment($authOrder, selectedChannel: \Modules\Platform\Enums\MidtransCoreChannel::Qris);

        $this->expectException(DomainException::class);
        $service->syncPaymentStatusFromMidtrans($authPayment);
    }

    /**
     * Ensure cancelPendingMidtransPayment cancels only trx_payments with tenant BYOG key and keeps order unpaid.
     */
    public function test_cancel_pending_midtrans_payment_uses_tenant_key_and_preserves_parent_order(): void
    {
        $this->seed(DatabaseSeeder::class);

        config([
            'services.midtrans.server_key' => 'SB-Mid-server-platform-forbidden',
            'services.midtrans.snap_sandbox_url' => 'https://app.sandbox.midtrans.com/snap/v1',
            'services.midtrans.core_sandbox_url' => 'https://api.sandbox.midtrans.com/v2',
        ]);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();

        $order = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $branch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1.00']],
            initialStatus: OrderStatus::Pending,
        );

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-cancel-cust-01',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-cancel-cust-01',
            ], 201),
            "https://api.sandbox.midtrans.com/v2/{$order->order_number}/cancel" => Http::response([
                'status_code' => '412',
                'status_message' => 'Merchant cannot modify the status of the transaction',
            ], 412),
        ]);

        $generator = app(\Modules\Transaction\Services\MidtransPaymentGeneratorService::class);
        $payment = $generator->generateSnapPayment($order, selectedChannel: \Modules\Platform\Enums\MidtransCoreChannel::BcaVa);

        $service = app(OrderPaymentService::class);
        $cancelledPayment = $service->cancelPendingMidtransPayment($payment, 'Customer switched method');

        $expectedTenantAuth = 'Basic '.base64_encode('SB-Mid-server-demo-rusunawa-sejahtera:');
        $unexpectedPlatformAuth = 'Basic '.base64_encode('SB-Mid-server-platform-forbidden:');

        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === "https://api.sandbox.midtrans.com/v2/{$order->order_number}/cancel"
            && $req->method() === 'POST'
            && $req->hasHeader('Authorization', $expectedTenantAuth));
        Http::assertNotSent(static fn (HttpClientRequest $req): bool => $req->hasHeader('Authorization', $unexpectedPlatformAuth));

        $this->assertSame(PaymentTransactionStatus::Failed, $cancelledPayment->status);
        $this->assertSame(OrderStatus::Pending, $order->refresh()->order_status);
        $this->assertSame(PaymentStatus::Unpaid, $order->payment_status);

        $this->assertTrue(
            OrderLog::query()
                ->withoutGlobalScope('company')
                ->where('order_id', $order->getKey())
                ->where('event', 'midtrans_payment_cancelled_by_customer')
                ->exists(),
        );

        /** Non-pending payment cannot be cancelled again. */
        $this->expectException(DomainException::class);
        $service->cancelPendingMidtransPayment($cancelledPayment);
    }

    /**
     * Ensure cancelPendingMidtransPayment rejects manual payments.
     */
    public function test_cancel_pending_midtrans_payment_rejects_manual_payments(): void
    {
        $company = Company::factory()->create();
        $order = $this->createSampleOrder($company, '100000.0000');
        $manualPayment = app(OrderPaymentService::class)->recordManualPayment($order, PaymentMethod::Cash, '50000.0000');

        $this->expectException(DomainException::class);
        app(OrderPaymentService::class)->cancelPendingMidtransPayment($manualPayment);
    }

    /**
     * Helper to create a single-item order with a fixed grand_total.
     */
    private function createSampleOrder(Company $company, string $unitPrice): Order
    {
        $branch = Branch::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => 'MAIN',
            'name' => 'Main Branch',
            'is_main' => true,
        ]);
        $category = Category::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'name' => 'General',
            'type' => CategoryType::Product,
        ]);
        $product = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'category_id' => $category->getKey(),
            'name' => 'Sample Product',
            'slug' => 'sample-product-'.$company->getKey(),
            'type' => ProductType::Goods,
            'track_stock' => false,
        ]);
        $variant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_id' => $product->getKey(),
            'name' => 'Default',
            'sku' => 'SMP-'.$company->getKey(),
            'unit' => ProductUnit::Pcs,
            'cost_price' => '10000.0000',
            'selling_price' => $unitPrice,
            'is_active' => true,
        ]);

        return app(OrderCreationService::class)->createOrder(
            company: $company,
            branch: $branch,
            channel: OrderChannel::Pos,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1.00']],
        );
    }
}
