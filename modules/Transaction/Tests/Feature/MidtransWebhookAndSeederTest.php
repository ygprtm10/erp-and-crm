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
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\PosShift;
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
        /** Arrange CV Mandiri Jasa (manual_only) and Rusunawa Sejahtera (own_midtrans). */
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

        $cvMandiri = Company::query()->where('slug', 'cv-mandiri-jasa')->firstOrFail();
        $jasaBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $cvMandiri->getKey())->firstOrFail();
        $jasaVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $cvMandiri->getKey())->where('sku', 'JASA-IT-MTN')->firstOrFail();

        $jasaOrder = app(OrderCreationService::class)->createOrder(
            company: $cvMandiri,
            branch: $jasaBranch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $jasaVariant->getKey(), 'qty' => '1.00']],
        );

        /** Platform transaction webhook route must not exist (404). */
        $this->postJson('/api/webhooks/midtrans/platform', [
            'order_id' => $jasaOrder->order_number,
        ])->assertNotFound();

        /** Manual-only tenant webhook signed with Platform key MUST be rejected with 403. */
        $this->postJson('/api/webhooks/midtrans/tenant/cv-mandiri-jasa', [
            'order_id' => $jasaOrder->order_number,
            'status_code' => '200',
            'gross_amount' => '1250000.00',
            'transaction_status' => 'settlement',
            'signature_key' => hash('sha512', $jasaOrder->order_number.'200'.'1250000.00'.$platformKey),
        ])->assertForbidden();

        /** Test tenant-scoped BYOG webhook route for Rusunawa Sejahtera. */
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $rusunBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $rusunVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'KMR-TIPE-A')->firstOrFail();

        $rusunOrder = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $rusunBranch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $rusunVariant->getKey(), 'qty' => '1.00']],
        );

        /** Forged signature on Rusunawa Sejahtera must return 403. */
        $this->postJson('/api/webhooks/midtrans/tenant/rusunawa-sejahtera', [
            'order_id' => $rusunOrder->order_number,
            'status_code' => '200',
            'gross_amount' => '750000.00',
            'transaction_status' => 'settlement',
            'signature_key' => 'invalid-signature',
        ])->assertForbidden();

        $tenantKey = 'SB-Mid-server-demo-rusunawa-sejahtera';
        $this->postJson('/api/webhooks/midtrans/tenant/rusunawa-sejahtera', [
            'order_id' => $rusunOrder->order_number,
            'status_code' => '200',
            'gross_amount' => '750000.00',
            'transaction_status' => 'settlement',
            'payment_type' => 'bank_transfer',
            'transaction_id' => 'HTTP-TENANT-01',
            'signature_key' => hash('sha512', $rusunOrder->order_number.'200'.'750000.00'.$tenantKey),
        ])->assertOk()->assertJsonPath('payment_status', 'paid');

        $this->assertSame(PaymentStatus::Paid, $rusunOrder->refresh()->payment_status);
    }

    /**
     * Ensure DatabaseSeeder runs TransactionDemoSeeder idempotently across all 3 Kledo demo tenants with accurate stock & P&L.
     */
    public function test_transaction_demo_seeder_is_idempotent_and_visible_in_stock_and_financial_reports(): void
    {
        /** Act by executing full DatabaseSeeder twice consecutively. */
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        /** Assert Toko Maju has 1 shift, 1 paid POS order, and 1 unpaid invoice. */
        $this->assertSame(1, PosShift::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->count());
        $this->assertSame(1, Order::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('channel', OrderChannel::Pos->value)->count());

        $order = Order::query()->withoutGlobalScope('company')->where('order_number', 'TRX-SEED-001')->firstOrFail();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame('150000.0000', $order->grand_total);

        /** Assert Beras 5kg stock reduced from 40.00 to 38.00 and Accounting has 4 journals (capital, expense, sales+COGS, purchase bill AP). */
        $berasVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('sku', 'BERAS-PW-5KG')->firstOrFail();
        $stock = InventoryStock::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('product_variant_id', $berasVariant->getKey())->firstOrFail();
        $this->assertSame('38.00', $stock->quantity);
        $this->assertSame(4, Journal::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->count());

        /** Assert Profit & Loss reflects 150,000 revenue - (500,000 expense + 120,000 COGS) = -470,000 net profit. */
        $pnl = app(FinancialReportService::class)->getProfitAndLoss(
            company: $tokoMaju,
            startDate: now()->startOfMonth(),
            endDate: now()->endOfMonth(),
        );
        $this->assertSame('150000.0000', $pnl->totalRevenue);
        $this->assertSame('620000.0000', $pnl->totalExpense);
        $this->assertSame('-470000.0000', $pnl->netProfit);

        /** Assert Rusunawa Sejahtera has 2 unpaid invoices (room rent & decimal laundry) and 1 paid warung POS sale. */
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $rentInvoice = Order::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('order_number', 'INV-RSN-001')->firstOrFail();
        $laundryInvoice = Order::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('order_number', 'INV-RSN-002')->firstOrFail();
        $warungPos = Order::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('order_number', 'POS-RSN-001')->firstOrFail();

        $this->assertSame(PaymentStatus::Unpaid, $rentInvoice->payment_status);
        $this->assertSame(PaymentStatus::Unpaid, $laundryInvoice->payment_status);
        $this->assertSame(PaymentStatus::Paid, $warungPos->payment_status);

        /** Assert CV Mandiri Jasa has 0 POS shifts, 1 paid B2B invoice, and 1 unpaid invoice. */
        $cvMandiri = Company::query()->where('slug', 'cv-mandiri-jasa')->firstOrFail();
        $this->assertSame(0, PosShift::query()->withoutGlobalScope('company')->where('company_id', $cvMandiri->getKey())->count());
        $this->assertSame(
            PaymentStatus::Paid,
            Order::query()->withoutGlobalScope('company')->where('company_id', $cvMandiri->getKey())->where('order_number', 'INV-JASA-001')->firstOrFail()->payment_status,
        );
        $this->assertSame(
            PaymentStatus::Unpaid,
            Order::query()->withoutGlobalScope('company')->where('company_id', $cvMandiri->getKey())->where('order_number', 'INV-JASA-002')->firstOrFail()->payment_status,
        );
    }
}
