<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\FinancialReportService;
use Modules\Core\Enums\ContactType;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\Tag;
use Modules\Platform\Enums\CompanyRole;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PurchaseBillStatus;
use Modules\Transaction\Enums\ReturnSettlementMethod;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Modules\Transaction\Services\PurchaseBillService;
use Modules\Transaction\Services\PurchaseReturnService;
use Modules\Transaction\Services\SalesReturnService;
use Tests\TestCase;

/**
 * Verifies SalesReturnService and PurchaseReturnService anti over-return, AR/AP Aging accuracy, stock mutations, journals, Tags, RBAC, and fallbacks.
 */
class ReturnsWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure SalesReturnService supports CreditBalance (reducing AR Aging) and CashRefund, restores stock, reverses COGS, propagates Tags, and prevents over-return.
     */
    public function test_sales_return_workflow_handles_credit_balance_cash_refund_stock_journals_and_anti_over_return(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $customer = Contact::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', 'PENGHUNI-101')->firstOrFail();
        $galon = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'WRG-GALON-19L')->firstOrFail();
        $warungTag = Tag::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('slug', 'warung')->firstOrFail();
        $cashAccount = Account::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', '1101')->firstOrFail();

        /** 1. Unpaid order of 4 Galon (4 x 22.000 = 88.000) tagged Warung -> CreditBalance return of 2 units (44.000). */
        $unpaidOrder = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $branch,
            channel: OrderChannel::Invoice,
            items: [
                ['product_variant_id' => (int) $galon->getKey(), 'qty' => '4.00'],
            ],
            contact: $customer,
            createdBy: $owner,
            dueDate: now()->addDays(5),
            initialStatus: OrderStatus::Pending,
            tagIds: [$warungTag->getKey()],
        );

        $orderItem = $unpaidOrder->items->firstOrFail();
        $stockBeforeReturn = (string) InventoryStock::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('product_variant_id', $galon->getKey())
            ->value('quantity');

        $arBefore = app(FinancialReportService::class)->getReceivablesAging($rusunawa, now(), $warungTag->getKey());

        $salesReturnService = app(SalesReturnService::class);
        $creditReturn = $salesReturnService->createReturn($rusunawa, $unpaidOrder, $owner, [
            'return_date' => now()->toDateString(),
            'settlement_method' => ReturnSettlementMethod::CreditBalance->value,
            'reason' => '2 galon rusak saat kirim',
            'items' => [
                ['order_item_id' => (int) $orderItem->getKey(), 'quantity' => '2.00'],
            ],
        ]);

        $this->assertSame('44000.0000', (string) $creditReturn->total_amount);
        $this->assertContains($warungTag->getKey(), $creditReturn->tags->pluck('id')->all());

        /** Stock must increase by +2.00 because inventory module is active. */
        $stockAfterReturn = (string) InventoryStock::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('product_variant_id', $galon->getKey())
            ->value('quantity');
        $this->assertSame(bcadd($stockBeforeReturn, '2.00', 2), bcadd($stockAfterReturn, '0', 2));

        /** AR Aging for Warung tag must decrease by exactly 44.000. */
        $arAfter = app(FinancialReportService::class)->getReceivablesAging($rusunawa, now(), $warungTag->getKey());
        $this->assertSame(
            bcsub($arBefore['totals']['total'], '44000.0000', 4),
            $arAfter['totals']['total'],
        );

        /** Accounting journal must balance: Dr 4102 (44k) / Cr 1104 (44k) + Dr 1201 (32k) / Cr 5101 (32k) with Warung tag. */
        $journal = Journal::query()->withoutGlobalScope('company')->with(['items.account', 'tags'])->findOrFail($creditReturn->journal_entry_id);
        $this->assertContains($warungTag->getKey(), $journal->tags->pluck('id')->all());
        $this->assertSame('44000.0000', (string) $journal->items->firstWhere('account.code', '4102')->debit);
        $this->assertSame('44000.0000', (string) $journal->items->firstWhere('account.code', '1104')->credit);
        $this->assertSame('32000.0000', (string) $journal->items->firstWhere('account.code', '1201')->debit);
        $this->assertSame('32000.0000', (string) $journal->items->firstWhere('account.code', '5101')->credit);

        /** Anti over-return: returning 3 more units (only 2 left) must throw DomainException. */
        $overReturnBlocked = false;
        try {
            $salesReturnService->createReturn($rusunawa, $unpaidOrder, $owner, [
                'return_date' => now()->toDateString(),
                'settlement_method' => ReturnSettlementMethod::CreditBalance->value,
                'items' => [
                    ['order_item_id' => (int) $orderItem->getKey(), 'quantity' => '3.00'],
                ],
            ]);
        } catch (DomainException) {
            $overReturnBlocked = true;
        }
        $this->assertTrue($overReturnBlocked, 'Over-returning beyond remaining order item quantity must fail.');

        /** 2. Paid order -> CashRefund return credits Cash account (1101). */
        $paidOrder = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $branch,
            channel: OrderChannel::Invoice,
            items: [
                ['product_variant_id' => (int) $galon->getKey(), 'qty' => '2.00'],
            ],
            contact: $customer,
            createdBy: $owner,
            initialStatus: OrderStatus::Completed,
            tagIds: [$warungTag->getKey()],
        );
        app(OrderPaymentService::class)->recordManualPayment(
            order: $paidOrder,
            method: PaymentMethod::Cash,
            amount: (string) $paidOrder->grand_total,
            account: $cashAccount,
            recordedBy: $owner,
        );

        $paidOrderItem = $paidOrder->items->firstOrFail();
        $cashReturn = $salesReturnService->createReturn($rusunawa, $paidOrder, $owner, [
            'return_date' => now()->toDateString(),
            'settlement_method' => ReturnSettlementMethod::CashRefund->value,
            'refund_account_id' => (int) $cashAccount->getKey(),
            'items' => [
                ['order_item_id' => (int) $paidOrderItem->getKey(), 'quantity' => '1.00'],
            ],
        ]);

        $cashJournal = Journal::query()->withoutGlobalScope('company')->with('items.account')->findOrFail($cashReturn->journal_entry_id);
        $this->assertSame('22000.0000', (string) $cashJournal->items->firstWhere('account.code', '4102')->debit);
        $this->assertSame('22000.0000', (string) $cashJournal->items->firstWhere('account.code', '1101')->credit);
    }

    /**
     * Ensure PurchaseReturnService reduces AP Aging, marks bill Paid on full credit return, deducts stock, enforces RBAC on CashRefund, and blocks over-return.
     */
    public function test_purchase_return_workflow_handles_credit_balance_cash_refund_rbac_stock_and_ap_aging(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $financeAdmin = User::query()->where('email', 'keuangan.rusunawa@test.com')->firstOrFail();
        $warehouse = User::query()->where('email', 'gudang.rusunawa@test.com')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $supplier = Contact::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', 'VEND-001')->firstOrFail();
        $sabun = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'WRG-SABUN-80G')->firstOrFail();
        $warungTag = Tag::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('slug', 'warung')->firstOrFail();
        $bankAccount = Account::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', '1102')->firstOrFail();

        /** 1. Unpaid PurchaseBill (10 Sabun x 3.500 = 35.000) -> WarehouseStaff creates CreditBalance return for all 10 units -> bill becomes Paid & AP Aging drops. */
        $bill = app(PurchaseBillService::class)->createBill($rusunawa, $owner, [
            'branch_id' => $branch->getKey(),
            'contact_id' => $supplier->getKey(),
            'bill_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'tags' => [$warungTag->getKey()],
            'items' => [
                ['product_variant_id' => $sabun->getKey(), 'quantity' => '10.00', 'unit_cost' => '3500.0000'],
            ],
        ]);
        $billItem = $bill->items->firstOrFail();

        $stockBefore = (string) InventoryStock::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('product_variant_id', $sabun->getKey())
            ->value('quantity');

        $apBefore = app(FinancialReportService::class)->getPayablesAging($rusunawa, now(), $warungTag->getKey());

        $purchaseReturnService = app(PurchaseReturnService::class);
        $creditReturn = $purchaseReturnService->createReturn($rusunawa, $bill, $warehouse, [
            'return_date' => now()->toDateString(),
            'settlement_method' => ReturnSettlementMethod::CreditBalance->value,
            'reason' => 'Kemasan penyok dari supplier',
            'items' => [
                ['purchase_bill_item_id' => (int) $billItem->getKey(), 'quantity' => '10.00'],
            ],
        ]);

        $bill->refresh();
        $this->assertSame(PurchaseBillStatus::Paid, $bill->status);
        $this->assertSame('0.0000', $bill->remainingAmount());
        $this->assertSame('35000.0000', (string) $creditReturn->total_amount);
        $this->assertContains($warungTag->getKey(), $creditReturn->tags->pluck('id')->all());

        /** Stock must decrease by 10.00. */
        $stockAfter = (string) InventoryStock::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('product_variant_id', $sabun->getKey())
            ->value('quantity');
        $this->assertSame(bcsub($stockBefore, '10.00', 2), bcadd($stockAfter, '0', 2));

        /** AP Aging must decrease by 35.000. */
        $apAfter = app(FinancialReportService::class)->getPayablesAging($rusunawa, now(), $warungTag->getKey());
        $this->assertSame(
            bcsub($apBefore['totals']['total'], '35000.0000', 4),
            $apAfter['totals']['total'],
        );

        /** Accounting journal: Dr 2101 Utang Usaha / Cr 1201 Persediaan Barang with Warung tag. */
        $journal = Journal::query()->withoutGlobalScope('company')->with(['items.account', 'tags'])->findOrFail($creditReturn->journal_entry_id);
        $this->assertContains($warungTag->getKey(), $journal->tags->pluck('id')->all());
        $this->assertSame('35000.0000', (string) $journal->items->firstWhere('account.code', '2101')->debit);
        $this->assertSame('35000.0000', (string) $journal->items->firstWhere('account.code', '1201')->credit);

        /** Anti over-return on fully returned bill throws DomainException. */
        $overReturnDenied = false;
        try {
            $purchaseReturnService->createReturn($rusunawa, $bill, $owner, [
                'return_date' => now()->toDateString(),
                'settlement_method' => ReturnSettlementMethod::CreditBalance->value,
                'items' => [
                    ['purchase_bill_item_id' => (int) $billItem->getKey(), 'quantity' => '1.00'],
                ],
            ]);
        } catch (DomainException) {
            $overReturnDenied = true;
        }
        $this->assertTrue($overReturnDenied);

        /** 2. Paid PurchaseBill -> CashRefund denied for WarehouseStaff (AuthorizationException), allowed for FinanceAdmin (Dr 1102 Bank / Cr 1201 Inventory). */
        $paidBill = app(PurchaseBillService::class)->createBill($rusunawa, $owner, [
            'branch_id' => $branch->getKey(),
            'contact_id' => $supplier->getKey(),
            'bill_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'tags' => [$warungTag->getKey()],
            'items' => [
                ['product_variant_id' => $sabun->getKey(), 'quantity' => '4.00', 'unit_cost' => '3500.0000'],
            ],
        ]);
        app(PurchaseBillService::class)->recordPayment($paidBill, $financeAdmin, [
            'payment_account_id' => (int) $bankAccount->getKey(),
            'payment_date' => now()->toDateString(),
            'amount' => '14000.0000',
        ]);
        $paidBillItem = $paidBill->items->firstOrFail();

        $warehouseDenied = false;
        try {
            $purchaseReturnService->createReturn($rusunawa, $paidBill, $warehouse, [
                'return_date' => now()->toDateString(),
                'settlement_method' => ReturnSettlementMethod::CashRefund->value,
                'refund_account_id' => (int) $bankAccount->getKey(),
                'items' => [
                    ['purchase_bill_item_id' => (int) $paidBillItem->getKey(), 'quantity' => '2.00'],
                ],
            ]);
        } catch (AuthorizationException) {
            $warehouseDenied = true;
        }
        $this->assertTrue($warehouseDenied, 'WarehouseStaff must be blocked from CashRefund purchase returns.');

        $cashRefundReturn = $purchaseReturnService->createReturn($rusunawa, $paidBill, $financeAdmin, [
            'return_date' => now()->toDateString(),
            'settlement_method' => ReturnSettlementMethod::CashRefund->value,
            'refund_account_id' => (int) $bankAccount->getKey(),
            'items' => [
                ['purchase_bill_item_id' => (int) $paidBillItem->getKey(), 'quantity' => '2.00'],
            ],
        ]);

        $refundJournal = Journal::query()->withoutGlobalScope('company')->with('items.account')->findOrFail($cashRefundReturn->journal_entry_id);
        $this->assertSame('7000.0000', (string) $refundJournal->items->firstWhere('account.code', '1102')->debit);
        $this->assertSame('7000.0000', (string) $refundJournal->items->firstWhere('account.code', '1201')->credit);
    }

    /**
     * Ensure SalesReturnService and PurchaseReturnService operate gracefully without inventory/accounting modules and enforce cross-tenant isolation.
     */
    public function test_returns_work_gracefully_without_inventory_or_accounting_and_block_cross_tenant_calls(): void
    {
        $companyA = Company::factory()->create(['slug' => 'basic-ret-a']);
        $companyB = Company::factory()->create(['slug' => 'basic-ret-b']);
        $ownerA = User::factory()->create(['is_super_admin' => false]);
        $companyA->users()->attach($ownerA->getKey(), ['is_owner' => true, 'role' => CompanyRole::Owner->value]);

        $branchA = Branch::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyA->getKey(),
            'code' => 'MAIN',
            'name' => 'Pusat A',
            'is_main' => true,
        ]);

        $contactA = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyA->getKey(),
            'code' => 'CNT-A1',
            'name' => 'Mitra A',
            'type' => ContactType::Both,
            'is_customer' => true,
            'is_vendor' => true,
        ]);

        $productA = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyA->getKey(),
            'name' => 'Jasa Desain',
            'slug' => 'jasa-desain',
            'type' => ProductType::Service,
            'track_stock' => false,
            'show_on_web' => false,
        ]);

        $variantA = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyA->getKey(),
            'product_id' => $productA->getKey(),
            'name' => 'Paket Logo',
            'sku' => 'JASA-LOGO',
            'unit' => ProductUnit::Paket,
            'cost_price' => '0.0000',
            'selling_price' => '200000.0000',
            'is_active' => true,
        ]);

        $orderA = app(OrderCreationService::class)->createOrder(
            company: $companyA,
            branch: $branchA,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => (int) $variantA->getKey(), 'qty' => '2.00']],
            contact: $contactA,
            createdBy: $ownerA,
        );
        $orderItemA = $orderA->items->firstOrFail();

        $salesReturnA = app(SalesReturnService::class)->createReturn($companyA, $orderA, $ownerA, [
            'return_date' => now()->toDateString(),
            'settlement_method' => ReturnSettlementMethod::CreditBalance->value,
            'items' => [['order_item_id' => (int) $orderItemA->getKey(), 'quantity' => '1.00']],
        ]);
        $this->assertNull($salesReturnA->journal_entry_id);
        $this->assertSame('200000.0000', (string) $salesReturnA->total_amount);

        $billA = app(PurchaseBillService::class)->createBill($companyA, $ownerA, [
            'branch_id' => $branchA->getKey(),
            'contact_id' => $contactA->getKey(),
            'bill_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'items' => [['item_name' => 'Biaya Lisensi Software', 'quantity' => '2.00', 'unit_cost' => '100000.0000']],
        ]);
        $billItemA = $billA->items->firstOrFail();

        $purchaseReturnA = app(PurchaseReturnService::class)->createReturn($companyA, $billA, $ownerA, [
            'return_date' => now()->toDateString(),
            'settlement_method' => ReturnSettlementMethod::CreditBalance->value,
            'items' => [['purchase_bill_item_id' => (int) $billItemA->getKey(), 'quantity' => '1.00']],
        ]);
        $this->assertNull($purchaseReturnA->journal_entry_id);
        $this->assertSame('100000.0000', (string) $purchaseReturnA->total_amount);

        /** Cross-tenant call passing companyB with companyA's order must throw DomainException. */
        $this->expectException(DomainException::class);
        app(SalesReturnService::class)->createReturn($companyB, $orderA, $ownerA, [
            'return_date' => now()->toDateString(),
            'settlement_method' => ReturnSettlementMethod::CreditBalance->value,
            'items' => [['order_item_id' => (int) $orderItemA->getKey(), 'quantity' => '1.00']],
        ]);
    }
}

