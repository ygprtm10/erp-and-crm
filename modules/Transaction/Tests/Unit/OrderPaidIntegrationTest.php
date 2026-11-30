<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Unit;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Enums\JournalStatus;
use Modules\Accounting\Enums\NormalBalance;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Core\Database\Seeders\CoreDemoSeeder;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Models\Branch;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\StockMovement;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Database\Seeders\TenantDemoSeeder;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Enums\PaymentGatewayMode;
use Modules\Platform\Events\CompanyRegistered;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Platform\Models\CompanySetting;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Events\OrderPaid;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Tests\TestCase;

/**
 * End-to-end integration tests verifying OrderPaid cross-module listeners across Core and Accounting (Zero Fund Holding).
 */
class OrderPaidIntegrationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure a paid BYOG own_midtrans order deducts stock and posts balanced revenue+COGS journal directly to Bank (1102).
     */
    public function test_paid_own_midtrans_order_triggers_stock_and_balanced_direct_bank_journal_idempotently(): void
    {
        /** Arrange Toko Maju with accounting active, switched to own_midtrans BYOG, and 50.00 initial stock. */
        $this->seed([
            SaasModuleSeeder::class,
            TenantDemoSeeder::class,
            CoreDemoSeeder::class,
            \Modules\Accounting\Database\Seeders\AccountingDemoSeeder::class,
        ]);

        $tenantServerKey = 'SB-Mid-server-toko-byog-integration';
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $setting = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->firstOrFail();

        $setting->update([
            'payment_gateway_mode' => PaymentGatewayMode::OwnMidtrans,
            'midtrans_server_key' => $tenantServerKey,
            'midtrans_client_key' => 'SB-Mid-client-toko-byog',
        ]);

        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('sku', 'KOPI-ARB-250')->firstOrFail();

        $order = app(OrderCreationService::class)->createOrder(
            company: $tokoMaju,
            branch: $branch,
            channel: OrderChannel::Pos,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '2.00']],
        );

        /** Act by settling 150,000.00 via tenant BYOG Midtrans webhook with 3,000 gateway fee. */
        $payment = app(OrderPaymentService::class)->handleMidtransWebhook([
            'order_id' => $order->order_number,
            'status_code' => '200',
            'gross_amount' => '150000.00',
            'transaction_status' => 'settlement',
            'payment_type' => 'qris',
            'transaction_id' => 'MID-INT-001',
            'gateway_fee_amount' => '3000.0000',
            'signature_key' => hash('sha512', $order->order_number.'200'.'150000.00'.$tenantServerKey),
        ], $tokoMaju);

        /** Assert 1: Core inventory stock reduced from 50.00 to 48.00 with reference to Order. */
        $stock = InventoryStock::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('product_variant_id', $variant->getKey())
            ->firstOrFail();

        $this->assertSame('48.00', $stock->quantity);
        $this->assertSame(
            1,
            StockMovement::query()
                ->withoutGlobalScope('company')
                ->where('reference_type', Order::class)
                ->where('reference_id', $order->getKey())
                ->count(),
        );

        /** Assert 2: Accounting posted a balanced Revenue + Gateway Fee + COGS + Inventory journal directly to 1102 Bank. */
        $journal = Journal::query()
            ->withoutGlobalScope('company')
            ->with('items')
            ->where('company_id', $tokoMaju->getKey())
            ->where('reference_type', Order::class)
            ->where('reference_id', $order->getKey())
            ->firstOrFail();

        $this->assertSame(JournalStatus::Posted, $journal->status);

        $accountsByCode = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->get()
            ->keyBy('code');

        $itemsByAccount = $journal->items->keyBy('account_id');

        $this->assertSame('147000.0000', $itemsByAccount->get($accountsByCode->get('1102')->getKey())->debit);
        $this->assertSame('3000.0000', $itemsByAccount->get($accountsByCode->get('6102')->getKey())->debit);
        $this->assertSame('150000.0000', $itemsByAccount->get($accountsByCode->get('4101')->getKey())->credit);
        $this->assertSame('90000.0000', $itemsByAccount->get($accountsByCode->get('5101')->getKey())->debit);
        $this->assertSame('90000.0000', $itemsByAccount->get($accountsByCode->get('1201')->getKey())->credit);

        /** Assert 3: Re-dispatching OrderPaid manually is 100% idempotent across all modules. */
        OrderPaid::dispatch($order->refresh(), $payment);

        $this->assertSame('48.00', $stock->refresh()->quantity);
        $this->assertSame(
            1,
            Journal::query()
                ->withoutGlobalScope('company')
                ->where('reference_type', Order::class)
                ->where('reference_id', $order->getKey())
                ->count(),
        );
    }

    /**
     * Ensure manual proof approval debits the mapped CompanyBankAccount ledger account and deducts stock only after approval.
     */
    public function test_manual_proof_submission_and_approval_debits_mapped_bank_account_and_deducts_stock(): void
    {
        $this->seed([
            SaasModuleSeeder::class,
            TenantDemoSeeder::class,
            CoreDemoSeeder::class,
            \Modules\Accounting\Database\Seeders\AccountingDemoSeeder::class,
        ]);

        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $owner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('sku', 'KOPI-ARB-250')->firstOrFail();

        $dedicatedBankLedger = Account::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'code' => '1102.01',
            'name' => 'Bank BCA Khusus Online',
            'type' => AccountType::Asset,
            'normal_balance' => NormalBalance::Debit,
            'is_system' => false,
        ]);

        $manualMethod = CompanyBankAccount::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'type' => ManualPaymentMethodType::BankTransfer,
            'label' => 'BCA Khusus Online',
            'bank_name' => 'BCA',
            'account_number' => '888999000',
            'account_holder' => 'Toko Maju',
            'accounting_account_id' => $dedicatedBankLedger->getKey(),
            'is_active' => true,
        ]);

        $order = app(OrderCreationService::class)->createOrder(
            company: $tokoMaju,
            branch: $branch,
            channel: OrderChannel::Web,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '2.00']],
        );

        $paymentService = app(OrderPaymentService::class);
        $submitted = $paymentService->submitManualPaymentProof(
            order: $order,
            manualPaymentMethodId: (int) $manualMethod->getKey(),
            amount: '150000.0000',
            proofImagePath: 'payment-proofs/toko-bca-001.jpg',
            senderName: 'Budi',
        );

        /** Before approval: status is waiting_verification, stock untouched (50.00), no journal created. */
        $this->assertSame(PaymentTransactionStatus::WaitingVerification, $submitted->status);
        $this->assertSame(PaymentStatus::Unpaid, $order->refresh()->payment_status);
        $this->assertSame(
            '50.00',
            InventoryStock::query()->withoutGlobalScope('company')->where('product_variant_id', $variant->getKey())->firstOrFail()->quantity,
        );
        $this->assertSame(
            0,
            Journal::query()->withoutGlobalScope('company')->where('reference_type', Order::class)->where('reference_id', $order->getKey())->count(),
        );

        /** Approve manual payment -> order becomes paid, stock becomes 48.00, journal debits 1102.01. */
        $approved = $paymentService->approveManualPayment($submitted, $owner);

        $this->assertSame(PaymentTransactionStatus::Paid, $approved->status);
        $this->assertSame(PaymentStatus::Paid, $order->refresh()->payment_status);
        $this->assertSame(
            '48.00',
            InventoryStock::query()->withoutGlobalScope('company')->where('product_variant_id', $variant->getKey())->firstOrFail()->quantity,
        );

        $journal = Journal::query()
            ->withoutGlobalScope('company')
            ->with('items')
            ->where('reference_type', Order::class)
            ->where('reference_id', $order->getKey())
            ->firstOrFail();

        $itemsByAccount = $journal->items->keyBy('account_id');
        $this->assertSame('150000.0000', $itemsByAccount->get($dedicatedBankLedger->getKey())->debit);
    }

    /**
     * Ensure an own_midtrans tenant without accounting module and track_stock=false skips journals and stock movements.
     */
    public function test_paid_order_on_own_midtrans_tenant_without_accounting_skips_journals_and_stock_movements(): void
    {
        /** Arrange an isolated own_midtrans tenant with accounting inactive and track_stock=false. */
        $this->seed(SaasModuleSeeder::class);

        $tenantServerKey = 'SB-Mid-server-isolated-own-01';
        $company = Company::factory()->create(['slug' => 'studio-no-acc']);
        CompanyRegistered::dispatch($company);

        $setting = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->firstOrFail();

        $setting->update([
            'payment_gateway_mode' => PaymentGatewayMode::OwnMidtrans,
            'midtrans_server_key' => $tenantServerKey,
            'midtrans_client_key' => 'SB-Mid-client-isolated-own-01',
        ]);

        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->firstOrFail();
        $product = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'name' => 'Paket Member Tanpa Akuntansi',
            'slug' => 'paket-no-acc',
            'type' => ProductType::Membership,
            'track_stock' => false,
            'show_on_web' => false,
        ]);
        $variant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_id' => $product->getKey(),
            'name' => '1 Bulan',
            'sku' => 'NOACC-01',
            'unit' => ProductUnit::Paket,
            'cost_price' => '0.0000',
            'selling_price' => '350000.0000',
            'is_active' => true,
        ]);

        $this->assertFalse($company->hasActiveModule('accounting'));

        $order = app(OrderCreationService::class)->createOrder(
            company: $company,
            branch: $branch,
            channel: OrderChannel::Membership,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1.00']],
        );

        /** Act by settling via tenant's own Midtrans server key. */
        app(OrderPaymentService::class)->handleMidtransWebhook([
            'order_id' => $order->order_number,
            'status_code' => '200',
            'gross_amount' => '350000.00',
            'transaction_status' => 'settlement',
            'payment_type' => 'qris',
            'transaction_id' => 'MID-OWN-001',
            'signature_key' => hash('sha512', $order->order_number.'200'.'350000.00'.$tenantServerKey),
        ], $company);

        /** Assert order settled cleanly with zero journals and zero stock movements. */
        $this->assertSame(PaymentStatus::Paid, $order->refresh()->payment_status);
        $this->assertSame(0, StockMovement::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->count());
        $this->assertSame(0, Journal::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->count());
    }
}
