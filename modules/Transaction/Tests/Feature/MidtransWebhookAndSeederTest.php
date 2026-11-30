<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Feature;

use App\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\FinancialReportService;
use Modules\Core\Database\Seeders\CoreDemoSeeder;
use Modules\Core\Models\Branch;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\ProductVariant;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Database\Seeders\TenantDemoSeeder;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderStage;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Models\PosShift;
use Modules\Transaction\Models\PosTable;
use Modules\Transaction\Services\OrderCreationService;
use Tests\TestCase;

/**
 * Feature tests verifying BYOG Tenant Midtrans HTTP webhook endpoints and idempotent TransactionDemoSeeder integration.
 */
class MidtransWebhookAndSeederTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure Tenant Midtrans HTTP webhook route validates BYOG tenant signatures and rejects manual_only or Platform keys.
     */
    public function test_http_tenant_midtrans_webhook_route_validates_byog_signatures_and_rejects_manual_only_tenants(): void
    {
        /** Arrange Toko Maju (manual_only) and Gym Sehat (own_midtrans). */
        $this->seed([
            SaasModuleSeeder::class,
            TenantDemoSeeder::class,
            CoreDemoSeeder::class,
        ]);

        $platformKey = 'SB-Mid-server-http-platform-not-for-tenants';
        config([
            'services.midtrans.server_key' => $platformKey,
            'services.midtrans.client_key' => 'SB-Mid-client-http-platform',
        ]);

        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $tokoBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $tokoVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('sku', 'KOPI-ARB-250')->firstOrFail();

        $tokoOrder = app(OrderCreationService::class)->createOrder(
            company: $tokoMaju,
            branch: $tokoBranch,
            channel: OrderChannel::Pos,
            items: [['product_variant_id' => $tokoVariant->getKey(), 'qty' => '1.00']],
        );

        /** Platform transaction webhook route must no longer exist (404). */
        $this->postJson('/api/webhooks/midtrans/platform', [
            'order_id' => $tokoOrder->order_number,
        ])->assertNotFound();

        /** Manual-only tenant webhook signed with Platform key MUST be rejected with 403. */
        $this->postJson('/api/webhooks/midtrans/tenant/toko-maju', [
            'order_id' => $tokoOrder->order_number,
            'status_code' => '200',
            'gross_amount' => '75000.00',
            'transaction_status' => 'settlement',
            'signature_key' => hash('sha512', $tokoOrder->order_number.'200'.'75000.00'.$platformKey),
        ])->assertForbidden();

        /** Test tenant-scoped BYOG webhook route for Gym Sehat. */
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();
        $gymBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->firstOrFail();
        $gymVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->where('sku', 'GYM-MONTHLY-01')->firstOrFail();

        $gymOrder = app(OrderCreationService::class)->createOrder(
            company: $gymSehat,
            branch: $gymBranch,
            channel: OrderChannel::Membership,
            items: [['product_variant_id' => $gymVariant->getKey(), 'qty' => '1.00']],
        );

        /** Forged signature on Gym Sehat must return 403. */
        $this->postJson('/api/webhooks/midtrans/tenant/gym-sehat', [
            'order_id' => $gymOrder->order_number,
            'status_code' => '200',
            'gross_amount' => '350000.00',
            'transaction_status' => 'settlement',
            'signature_key' => 'invalid-signature',
        ])->assertForbidden();

        $tenantKey = 'SB-Mid-server-demo-gym-sehat';
        $this->postJson('/api/webhooks/midtrans/tenant/gym-sehat', [
            'order_id' => $gymOrder->order_number,
            'status_code' => '200',
            'gross_amount' => '350000.00',
            'transaction_status' => 'settlement',
            'payment_type' => 'bank_transfer',
            'transaction_id' => 'HTTP-TENANT-01',
            'signature_key' => hash('sha512', $gymOrder->order_number.'200'.'350000.00'.$tenantKey),
        ])->assertOk()->assertJsonPath('payment_status', 'paid');

        $this->assertSame(PaymentStatus::Paid, $gymOrder->refresh()->payment_status);
    }

    /**
     * Ensure DatabaseSeeder runs TransactionDemoSeeder idempotently across all target business domains including waiting_verification proof.
     */
    public function test_transaction_demo_seeder_is_idempotent_and_visible_in_stock_and_financial_reports(): void
    {
        /** Act by executing full DatabaseSeeder twice consecutively. */
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        /** Assert Toko Maju has 0 QR tables (qr_order inactive), 1 shift, and 1 paid grocery POS order. */
        $this->assertSame(0, PosTable::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->count());
        $this->assertSame(1, PosShift::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->count());
        $this->assertSame(1, Order::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('channel', OrderChannel::Pos->value)->count());

        $order = Order::query()->withoutGlobalScope('company')->where('order_number', 'TRX-SEED-001')->firstOrFail();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame('150000.0000', $order->grand_total);

        /** Assert Beras 5kg stock reduced from 40.00 to 38.00 and Accounting has 3 journals (capital, expense, sales+COGS). */
        $berasVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('sku', 'BERAS-PW-5KG')->firstOrFail();
        $stock = InventoryStock::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('product_variant_id', $berasVariant->getKey())->firstOrFail();
        $this->assertSame('38.00', $stock->quantity);
        $this->assertSame(3, Journal::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->count());

        /** Assert Profit & Loss reflects 150,000 revenue - (500,000 expense + 120,000 COGS) = -470,000 net profit. */
        $pnl = app(FinancialReportService::class)->getProfitAndLoss(
            company: $tokoMaju,
            startDate: now()->startOfMonth(),
            endDate: now()->endOfMonth(),
        );
        $this->assertSame('150000.0000', $pnl->totalRevenue);
        $this->assertSame('620000.0000', $pnl->totalExpense);
        $this->assertSame('-470000.0000', $pnl->netProfit);

        /** Assert Kopi Nusantara, Prima Service (including waiting_verification proof), Kost Harmoni, Gaya Studio, and Nusantara Group transaction fixtures. */
        $kopiNusantara = Company::query()->where('slug', 'kopi-nusantara')->firstOrFail();
        $this->assertSame(3, PosTable::query()->withoutGlobalScope('company')->where('company_id', $kopiNusantara->getKey())->count());
        $this->assertTrue(PosTable::query()->withoutGlobalScope('company')->where('qr_token', 'qr_demo_kopi_meja_01')->exists());

        $primaService = Company::query()->where('slug', 'prima-service')->firstOrFail();
        $primaInvoice = Order::query()->withoutGlobalScope('company')->where('company_id', $primaService->getKey())->where('order_number', 'TRX-JASA-INV-001')->firstOrFail();
        $this->assertSame(PaymentStatus::Partial, $primaInvoice->payment_status);
        $this->assertNotNull($primaInvoice->due_date);
        $this->assertSame(2, OrderStage::query()->withoutGlobalScope('company')->where('order_id', $primaInvoice->getKey())->count());

        $primaPendingOrder = Order::query()->withoutGlobalScope('company')->where('company_id', $primaService->getKey())->where('order_number', 'TRX-JASA-INV-002')->firstOrFail();
        $this->assertSame(PaymentStatus::Unpaid, $primaPendingOrder->payment_status);
        $waitingProof = Payment::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $primaService->getKey())
            ->where('order_id', $primaPendingOrder->getKey())
            ->firstOrFail();
        $this->assertSame(PaymentTransactionStatus::WaitingVerification, $waitingProof->status);
        $this->assertNotNull($waitingProof->company_bank_account_id);
        $this->assertNotNull($waitingProof->proof_image_path);

        $kostHarmoni = Company::query()->where('slug', 'kost-harmoni')->firstOrFail();
        $kostInvoice = Order::query()->withoutGlobalScope('company')->where('company_id', $kostHarmoni->getKey())->where('order_number', 'TRX-KOST-INV-001')->firstOrFail();
        $this->assertSame(PaymentStatus::Paid, $kostInvoice->payment_status);

        $gayaStudio = Company::query()->where('slug', 'gaya-studio')->firstOrFail();
        $salonOrder = Order::query()->withoutGlobalScope('company')->where('company_id', $gayaStudio->getKey())->where('order_number', 'TRX-SALON-POS-001')->firstOrFail();
        $this->assertSame(PaymentStatus::Paid, $salonOrder->payment_status);
        $this->assertNotNull($salonOrder->salesperson_employee_id);

        $nusantaraGroup = Company::query()->where('slug', 'nusantara-group')->firstOrFail();
        $this->assertTrue(PosTable::query()->withoutGlobalScope('company')->where('company_id', $nusantaraGroup->getKey())->where('qr_token', 'qr_demo_nusantara_meja_01')->exists());
        $this->assertTrue(Order::query()->withoutGlobalScope('company')->where('company_id', $nusantaraGroup->getKey())->where('order_number', 'TRX-NUSANTARA-POS-001')->exists());
    }
}
