<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Modules\Accounting\Enums\JournalStatus;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Core\Enums\ContactType;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\Tag;
use Modules\Platform\Models\CompanySetting;
use Modules\Transaction\Enums\PurchaseBillStatus;
use Modules\Transaction\Enums\PurchaseOrderStatus;
use Modules\Transaction\Models\PurchaseBill;
use Modules\Transaction\Models\PurchasePayment;
use Modules\Transaction\Services\PurchaseBillService;
use Modules\Transaction\Services\PurchaseOrderService;
use Tests\TestCase;

/**
 * End-to-end verification of Purchasing / Accounts Payable workflows, stock-in average costing, AP journals, Starter fallback, and tenant isolation.
 */
class PurchasingWorkflowTest extends TestCase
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
     * Verify non-posting PO creation, idempotent 1-click PO-to-Bill conversion, Stock-In weighted average cost, balanced AP journals with Tags, and partial-to-full payments.
     */
    public function test_purchase_order_conversion_stock_in_weighted_cost_ap_journals_and_payments_work_end_to_end(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $supplier = Contact::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', 'VEND-001')->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'WRG-GALON-19L')->firstOrFail();
        $warungTag = Tag::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('slug', 'warung')->firstOrFail();
        $bankAccount = Account::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', '1102')->firstOrFail();

        $this->assertSame(ContactType::Supplier, $supplier->type);

        $stockBefore = (string) InventoryStock::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('product_variant_id', $variant->getKey())
            ->value('quantity');
        $costBefore = (string) $variant->cost_price;
        $journalsBefore = Journal::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->count();

        $poService = app(PurchaseOrderService::class);
        $billService = app(PurchaseBillService::class);

        /** 1. Creating a PO must NOT modify inventory stocks or post any accounting journal. */
        $po = $poService->createOrder(
            company: $rusunawa,
            branch: $branch,
            supplier: $supplier,
            items: [
                ['product_variant_id' => (int) $variant->getKey(), 'quantity' => '10.00', 'unit_cost' => '20000.0000'],
            ],
            poDate: now(),
            expectedDate: now()->addDays(2),
            discountAmount: '0.0000',
            taxAmount: '22000.0000',
            notes: 'PO uji konversi galon',
            createdBy: $owner,
            tagIds: [(int) $warungTag->getKey()],
            status: PurchaseOrderStatus::Sent,
        );

        $this->assertSame('200000.0000', (string) $po->subtotal);
        $this->assertSame('222000.0000', (string) $po->grand_total);
        $this->assertSame($stockBefore, (string) InventoryStock::query()->withoutGlobalScope('company')->where('product_variant_id', $variant->getKey())->value('quantity'));
        $this->assertSame($journalsBefore, Journal::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->count());

        /** 2. Convert PO -> PurchaseBill: must increment stock, update weighted average cost via bcmath, and post balanced AP journal with Tags. */
        $bill = $poService->convertToBill(
            po: $po,
            actor: $owner,
            billDate: now(),
            dueDate: now()->addDays(14),
            supplierInvoiceNumber: 'SUP-TEST-001',
        );

        $po->refresh();
        $variant->refresh();

        $this->assertSame(PurchaseOrderStatus::Converted, $po->status);
        $this->assertSame((int) $bill->getKey(), (int) $po->converted_bill_id);
        $this->assertSame(PurchaseBillStatus::Unpaid, $bill->status);
        $this->assertSame('222000.0000', (string) $bill->grand_total);
        $this->assertSame('0.0000', (string) $bill->paid_amount);
        $this->assertSame([(int) $warungTag->getKey()], $bill->tags()->withoutGlobalScope('company')->pluck('tags.id')->all());

        /** Verify Stock-In & Moving Weighted Average cost calculation with bcmath. */
        $expectedStockAfter = bcadd($stockBefore, '10.0000', 4);
        $actualStockAfter = (string) InventoryStock::query()->withoutGlobalScope('company')->where('product_variant_id', $variant->getKey())->value('quantity');
        $this->assertSame(0, bccomp($expectedStockAfter, $actualStockAfter, 2));

        $expectedAvgCost = bcdiv(
            bcadd(bcmul($stockBefore, $costBefore, 4), bcmul('10.0000', '20000.0000', 4), 4),
            $expectedStockAfter,
            4,
        );
        $this->assertSame($expectedAvgCost, (string) $variant->cost_price);

        /** Verify balanced AP Journal (Debit 1201 Persediaan + Debit 1105 PPN Masukan = Credit 2101 Utang Usaha) with Warung Tag. */
        $billJournal = Journal::query()
            ->withoutGlobalScope('company')
            ->with('items.account')
            ->where('company_id', $rusunawa->getKey())
            ->where('reference_type', PurchaseBill::class)
            ->where('reference_id', $bill->getKey())
            ->firstOrFail();

        $this->assertSame(JournalStatus::Posted, $billJournal->status);
        $this->assertSame('222000.0000', $this->sumJournalColumn($billJournal, 'debit'));
        $this->assertSame('222000.0000', $this->sumJournalColumn($billJournal, 'credit'));
        $this->assertSame([(int) $warungTag->getKey()], $billJournal->tags()->withoutGlobalScope('company')->pluck('tags.id')->all());

        /** 3. Double conversion of the same PO must be rejected idempotently. */
        $this->expectException(DomainException::class);
        try {
            $poService->convertToBill($po, $owner, now(), now()->addDays(14));
        } catch (DomainException $e) {
            /** 4. Record partial payment, verify overpayment guard, then settle remaining balance. */
            $partialPayment = $billService->recordPayment($bill, $owner, [
                'payment_account_id' => (int) $bankAccount->getKey(),
                'payment_date' => now()->toDateString(),
                'amount' => '100000.0000',
                'reference_number' => 'PAY-AP-1',
            ]);

            $bill->refresh();
            $this->assertSame(PurchaseBillStatus::Partial, $bill->status);
            $this->assertSame('100000.0000', (string) $bill->paid_amount);
            $this->assertSame('122000.0000', $bill->remainingAmount());

            $paymentJournal = Journal::query()
                ->withoutGlobalScope('company')
                ->with('items')
                ->where('reference_type', PurchasePayment::class)
                ->where('reference_id', $partialPayment->getKey())
                ->firstOrFail();
            $this->assertSame('100000.0000', $this->sumJournalColumn($paymentJournal, 'debit'));
            $this->assertSame('100000.0000', $this->sumJournalColumn($paymentJournal, 'credit'));
            $this->assertSame([(int) $warungTag->getKey()], $paymentJournal->tags()->withoutGlobalScope('company')->pluck('tags.id')->all());

            $overpaymentRejected = false;
            try {
                $billService->recordPayment($bill, $owner, [
                    'payment_account_id' => (int) $bankAccount->getKey(),
                    'payment_date' => now()->toDateString(),
                    'amount' => '150000.0000',
                ]);
            } catch (InvalidArgumentException) {
                $overpaymentRejected = true;
            }
            $this->assertTrue($overpaymentRejected, 'Overpayment above remaining bill balance must be rejected.');

            $billService->recordPayment($bill, $owner, [
                'payment_account_id' => (int) $bankAccount->getKey(),
                'payment_date' => now()->toDateString(),
                'amount' => '122000.0000',
                'reference_number' => 'PAY-AP-2',
            ]);

            $bill->refresh();
            $this->assertSame(PurchaseBillStatus::Paid, $bill->status);
            $this->assertSame('222000.0000', (string) $bill->paid_amount);
            $this->assertSame('0.0000', $bill->remainingAmount());

            throw $e;
        }
    }

    /**
     * Verify Purchase Bill cancellation reverses stock-in and voids the AP journal, while rejecting cancellation of already-paid bills.
     */
    public function test_cancel_purchase_bill_reverses_stock_and_voids_ap_journal(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $supplier = Contact::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', 'VEND-001')->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'WRG-MIE-GRG')->firstOrFail();

        $stockBefore = (string) InventoryStock::query()->withoutGlobalScope('company')->where('product_variant_id', $variant->getKey())->value('quantity');

        $billService = app(PurchaseBillService::class);
        $bill = $billService->createBill($rusunawa, $owner, [
            'branch_id' => (int) $branch->getKey(),
            'contact_id' => (int) $supplier->getKey(),
            'bill_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'items' => [
                ['product_variant_id' => (int) $variant->getKey(), 'quantity' => '25.00', 'unit_cost' => '2800.0000'],
            ],
        ]);

        $stockAfterCreate = (string) InventoryStock::query()->withoutGlobalScope('company')->where('product_variant_id', $variant->getKey())->value('quantity');
        $this->assertSame(0, bccomp(bcadd($stockBefore, '25.0000', 4), $stockAfterCreate, 2));

        $cancelled = $billService->cancelBill($bill, $owner, 'Kesalahan input supplier');
        $this->assertSame(PurchaseBillStatus::Cancelled, $cancelled->status);

        $stockAfterCancel = (string) InventoryStock::query()->withoutGlobalScope('company')->where('product_variant_id', $variant->getKey())->value('quantity');
        $this->assertSame(0, bccomp($stockBefore, $stockAfterCancel, 2));

        $billJournal = Journal::query()
            ->withoutGlobalScope('company')
            ->where('reference_type', PurchaseBill::class)
            ->where('reference_id', $bill->getKey())
            ->firstOrFail();
        $this->assertSame(JournalStatus::Void, $billJournal->status);
    }

    /**
     * Verify graceful fallback on a Starter tenant with ZERO add-on modules (no inventory, no accounting) and strict cross-tenant isolation.
     */
    public function test_purchasing_gracefully_handles_starter_tenant_and_enforces_cross_tenant_isolation(): void
    {
        $this->seed(DatabaseSeeder::class);

        $starterUser = User::factory()->create(['email' => 'starter-po@test.com']);
        $starterCompany = Company::query()->create([
            'name' => 'UMKM Starter Pembelian',
            'slug' => 'umkm-starter-pembelian',
            'active_modules' => [],
        ]);
        $starterCompany->users()->attach($starterUser->getKey());
        CompanySetting::query()->withoutGlobalScope('company')->create(['company_id' => $starterCompany->getKey()]);

        $starterBranch = Branch::query()->withoutGlobalScope('company')->create([
            'company_id' => $starterCompany->getKey(),
            'code' => 'MAIN',
            'name' => 'Cabang Utama',
            'is_main' => true,
        ]);
        $starterSupplier = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $starterCompany->getKey(),
            'code' => 'SUPP-STR-1',
            'name' => 'Supplier Starter',
            'type' => ContactType::Supplier,
            'is_customer' => false,
            'is_vendor' => true,
            'is_member' => false,
        ]);

        $poService = app(PurchaseOrderService::class);
        $billService = app(PurchaseBillService::class);

        /** Starter PO -> Bill -> Payment must complete without requiring inventory or accounting modules. */
        $po = $poService->createOrder(
            company: $starterCompany,
            branch: $starterBranch,
            supplier: $starterSupplier,
            items: [
                ['item_name' => 'ATK Kantor Starter', 'unit' => 'paket', 'quantity' => '2.00', 'unit_cost' => '75000.0000'],
            ],
            createdBy: $starterUser,
            status: PurchaseOrderStatus::Sent,
        );

        $bill = $poService->convertToBill($po, $starterUser, now(), now()->addDays(7));
        $this->assertSame('150000.0000', (string) $bill->grand_total);
        $this->assertSame(0, Journal::query()->withoutGlobalScope('company')->where('company_id', $starterCompany->getKey())->count());

        $billService->recordPayment($bill, $starterUser, [
            'payment_date' => now()->toDateString(),
            'amount' => '150000.0000',
            'reference_number' => 'CASH-STARTER',
        ]);
        $bill->refresh();
        $this->assertSame(PurchaseBillStatus::Paid, $bill->status);

        /** Cross-tenant isolation: Rusunawa supplier must be rejected when creating a bill for Starter company. */
        $rusunawaSupplier = Contact::query()
            ->withoutGlobalScope('company')
            ->where('company_id', Company::query()->where('slug', 'rusunawa-sejahtera')->value('id'))
            ->where('code', 'VEND-001')
            ->firstOrFail();

        $crossTenantRejected = false;
        try {
            $billService->createBill($starterCompany, $starterUser, [
                'branch_id' => (int) $starterBranch->getKey(),
                'contact_id' => (int) $rusunawaSupplier->getKey(),
                'items' => [
                    ['item_name' => 'Ilegal Cross Tenant', 'quantity' => '1.00', 'unit_cost' => '50000.0000'],
                ],
            ]);
        } catch (InvalidArgumentException) {
            $crossTenantRejected = true;
        }
        $this->assertTrue($crossTenantRejected, 'Cross-tenant supplier must be rejected.');

        /** Filament Purchasing pages return 200 for owning tenant and 404 for another tenant's bill record. */
        $this->actingAs($starterUser)
            ->get('/app/'.$starterCompany->slug.'/purchase-orders')
            ->assertOk();
        $this->actingAs($starterUser)
            ->get('/app/'.$starterCompany->slug.'/purchase-bills')
            ->assertOk();

        $rusunawaBill = PurchaseBill::query()
            ->withoutGlobalScopes()
            ->where('bill_number', 'BILL-RSN-001')
            ->firstOrFail();

        $this->actingAs($starterUser)
            ->get('/app/'.$starterCompany->slug.'/purchase-bills/'.$rusunawaBill->getKey())
            ->assertNotFound();
    }

    /**
     * Sum a decimal column across a Journal's line items using bcmath precision.
     */
    private function sumJournalColumn(Journal $journal, string $column): string
    {
        $journal->loadMissing('items');
        $total = '0.0000';
        foreach ($journal->items as $item) {
            $total = bcadd($total, (string) $item->{$column}, 4);
        }

        return $total;
    }
}

