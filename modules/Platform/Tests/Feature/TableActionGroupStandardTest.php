<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Accounting\Filament\Resources\AccountResource;
use Modules\Accounting\Filament\Resources\ExpenseResource;
use Modules\Accounting\Filament\Resources\JournalResource;
use Modules\Accounting\Models\Account;
use Modules\Core\Filament\Resources\InventoryStockResource;
use Modules\Core\Filament\Resources\ProductResource;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Platform\Filament\Admin\Resources\BlogPostResource;
use Modules\Platform\Filament\Admin\Resources\CompanyResource;
use Modules\Platform\Filament\Admin\Resources\CompanyResource\RelationManagers\CompanyModulesRelationManager;
use Modules\Platform\Filament\Admin\Resources\CompanyResource\RelationManagers\SubscriptionInvoicesRelationManager;
use Modules\Platform\Filament\Admin\Resources\HelpArticleResource;
use Modules\Platform\Filament\Admin\Resources\LandingMediaSlotResource;
use Modules\Platform\Filament\Admin\Resources\PlatformUserResource;
use Modules\Platform\Filament\Admin\Resources\SubscriptionInvoiceResource;
use Modules\Platform\Filament\Admin\Widgets\BackofficeRecentActivityWidget;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PurchaseBillStatus;
use Modules\Transaction\Enums\SalesQuoteStatus;
use Modules\Transaction\Filament\Resources\OrderResource;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\ListOrders;
use Modules\Transaction\Filament\Resources\OrderResource\RelationManagers\OrderPaymentsRelationManager;
use Modules\Transaction\Filament\Resources\PaymentVerificationResource;
use Modules\Transaction\Filament\Resources\PurchaseBillResource;
use Modules\Transaction\Filament\Resources\PurchaseBillResource\Pages\ListPurchaseBills;
use Modules\Transaction\Filament\Resources\PurchaseOrderResource;
use Modules\Transaction\Filament\Resources\RecurringInvoiceResource;
use Modules\Transaction\Filament\Resources\RecurringInvoiceResource\RelationManagers\GeneratedOrdersRelationManager;
use Modules\Transaction\Filament\Resources\SalesQuoteResource;
use Modules\Transaction\Filament\Resources\SalesQuoteResource\Pages\ListSalesQuotes;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\PurchaseBill;
use Modules\Transaction\Services\SalesQuoteService;
use Tests\TestCase;

/**
 * Verifies the uniform Filament 5 ActionGroup UI standard across all /app and /backoffice tables,
 * Livewire execution of grouped actions, and strict RBAC enforcement inside ActionGroups.
 */
class TableActionGroupStandardTest extends TestCase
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
     * Audit every registered Resource, RelationManager, and TableWidget across /app and /backoffice
     * to guarantee that tables with > 2 record actions use a standardized ActionGroup and tables with <= 2 stay inline.
     */
    public function test_all_app_and_backoffice_tables_follow_filament_5_action_group_standard(): void
    {
        $this->seed(DatabaseSeeder::class);

        $superAdmin = User::query()->where('is_super_admin', true)->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();

        $groupedResources = [];
        $inlineResources = [];

        /** Audit all Tenant (/app) panel resources. */
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        $appHasTableMock = $this->createMock(HasTable::class);

        foreach (Filament::getPanel('app')->getResources() as $resourceClass) {
            $table = $resourceClass::table(Table::make($appHasTableMock));
            $this->assertTableConformsToActionGroupStandard($resourceClass, $table, $groupedResources, $inlineResources);
        }

        /** Audit representative Tenant (/app) RelationManagers with record actions. */
        foreach ([OrderPaymentsRelationManager::class, GeneratedOrdersRelationManager::class] as $relationManagerClass) {
            $manager = new $relationManagerClass();
            $table = $manager->table(Table::make($appHasTableMock));
            $this->assertTableConformsToActionGroupStandard($relationManagerClass, $table, $groupedResources, $inlineResources);
        }

        /** Audit all Super Admin (/backoffice) panel resources. */
        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant(null, isQuiet: true);

        $adminHasTableMock = $this->createMock(HasTable::class);

        foreach (Filament::getPanel('admin')->getResources() as $resourceClass) {
            $table = $resourceClass::table(Table::make($adminHasTableMock));
            $this->assertTableConformsToActionGroupStandard($resourceClass, $table, $groupedResources, $inlineResources);
        }

        /** Audit Super Admin (/backoffice) RelationManagers and TableWidget. */
        foreach ([CompanyModulesRelationManager::class, SubscriptionInvoicesRelationManager::class, BackofficeRecentActivityWidget::class] as $tableComponentClass) {
            $component = new $tableComponentClass();
            $table = $component->table(Table::make($adminHasTableMock));
            $this->assertTableConformsToActionGroupStandard($tableComponentClass, $table, $groupedResources, $inlineResources);
        }

        /** Confirm all 14 tables with > 2 actions are wrapped in ActionGroup. */
        $expectedGrouped = [
            SalesQuoteResource::class,
            OrderResource::class,
            OrderPaymentsRelationManager::class,
            PaymentVerificationResource::class,
            PurchaseOrderResource::class,
            PurchaseBillResource::class,
            RecurringInvoiceResource::class,
            ExpenseResource::class,
            JournalResource::class,
            InventoryStockResource::class,
            CompanyResource::class,
            SubscriptionInvoiceResource::class,
            BlogPostResource::class,
            HelpArticleResource::class,
        ];

        foreach ($expectedGrouped as $expectedClass) {
            $this->assertContains($expectedClass, $groupedResources, "Expected {$expectedClass} to wrap > 2 actions in ActionGroup.");
        }

        /** Confirm representative <= 2 action tables remain inline without unnecessary ActionGroup wrappers. */
        foreach ([
            AccountResource::class,
            ProductResource::class,
            LandingMediaSlotResource::class,
            PlatformUserResource::class,
        ] as $expectedInlineClass) {
            $this->assertContains($expectedInlineClass, $inlineResources, "Expected {$expectedInlineClass} (<= 2 actions) to stay inline.");
        }
    }

    /**
     * Ensure grouped actions inside ActionGroup remain callable via Livewire (convertToOrder, recordPayment, printPdf).
     */
    public function test_grouped_table_actions_remain_callable_and_functional_via_livewire(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $contact = Contact::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', 'PENGHUNI-101')->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'WRG-GALON-19L')->firstOrFail();
        $bankAccount = Account::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', '1102')->firstOrFail();

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        /** 1. SalesQuoteResource: verify printPdf URL and execute convertToOrder inside ActionGroup. */
        $quote = app(SalesQuoteService::class)->createQuote(
            company: $rusunawa,
            branch: $branch,
            items: [
                ['product_variant_id' => (int) $variant->getKey(), 'quantity' => '2.00', 'unit_price' => '21000.0000'],
            ],
            contact: $contact,
            quoteDate: now(),
            validUntil: now()->addDays(7),
            discountAmount: '0.0000',
            taxAmount: '0.0000',
            notes: 'Quote ActionGroup verification',
            createdBy: $owner,
        );

        Livewire::test(ListSalesQuotes::class)
            ->assertActionVisible(TestAction::make('printPdf')->table($quote))
            ->assertActionHasUrl(
                TestAction::make('printPdf')->table($quote),
                route('transaction.print.sales-quote-pdf', [
                    'company' => $rusunawa->slug,
                    'salesQuoteId' => $quote->getKey(),
                ]),
            )
            ->assertActionVisible(TestAction::make('convertToOrder')->table($quote))
            ->callAction(TestAction::make('convertToOrder')->table($quote), data: [
                'due_date' => now()->addDays(7)->toDateString(),
                'send_whatsapp' => false,
            ])
            ->assertHasNoActionErrors();

        $quote->refresh();
        $this->assertSame(SalesQuoteStatus::Converted, $quote->status);
        $this->assertNotNull($quote->converted_order_id);

        $convertedOrder = Order::query()->withoutGlobalScope('company')->findOrFail($quote->converted_order_id);

        /** 2. OrderResource: verify printPdf and execute recordPayment inside ActionGroup. */
        Livewire::test(ListOrders::class)
            ->assertActionVisible(TestAction::make('printPdf')->table($convertedOrder))
            ->assertActionVisible(TestAction::make('recordPayment')->table($convertedOrder))
            ->callAction(TestAction::make('recordPayment')->table($convertedOrder), data: [
                'payment_method' => PaymentMethod::Cash->value,
                'account_id' => $bankAccount->getKey(),
                'amount' => '42000',
                'notes' => 'Pelunasan via ActionGroup test',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(PaymentStatus::Paid, $convertedOrder->refresh()->payment_status);

        /** 3. PurchaseBillResource: verify Owner can execute recordPayment inside ActionGroup. */
        $unpaidBill = PurchaseBill::query()
            ->withoutGlobalScopes()
            ->where('company_id', $rusunawa->getKey())
            ->where('bill_number', 'BILL-RSN-002')
            ->firstOrFail();

        Livewire::test(ListPurchaseBills::class)
            ->assertActionVisible(TestAction::make('printPdf')->table($unpaidBill))
            ->assertActionVisible(TestAction::make('recordPayment')->table($unpaidBill))
            ->callAction(TestAction::make('recordPayment')->table($unpaidBill), data: [
                'payment_date' => now()->toDateString(),
                'amount' => '15000',
                'payment_account_id' => $bankAccount->getKey(),
                'payment_method' => 'bank_transfer',
                'reference_number' => 'AG-AP-001',
            ])
            ->assertHasNoActionErrors();

        $unpaidBill->refresh();
        $this->assertContains($unpaidBill->status, [PurchaseBillStatus::Partial, PurchaseBillStatus::Paid]);
        $this->assertSame('15000.0000', (string) $unpaidBill->paid_amount);
    }

    /**
     * Ensure RBAC restrictions remain strictly enforced inside PurchaseBillResource ActionGroup for WarehouseStaff,
     * and verify Filament 5 automatically hides an ActionGroup when all child actions are hidden.
     */
    public function test_purchase_bill_action_group_enforces_rbac_for_warehouse_staff_and_hides_empty_action_groups(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $warehouseStaff = User::query()->where('email', 'gudang.rusunawa@test.com')->firstOrFail();

        $unpaidBill = PurchaseBill::query()
            ->withoutGlobalScopes()
            ->where('company_id', $rusunawa->getKey())
            ->where('bill_number', 'BILL-RSN-002')
            ->firstOrFail();

        $this->actingAs($warehouseStaff);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        /** WarehouseStaff can view and print bills, but MUST NOT see or execute recordPayment / cancelBill inside ActionGroup. */
        $this->assertFalse(PurchaseBillResource::canManagePurchasePayments());

        Livewire::test(ListPurchaseBills::class)
            ->assertActionVisible(TestAction::make('view')->table($unpaidBill))
            ->assertActionVisible(TestAction::make('printPdf')->table($unpaidBill))
            ->assertActionHidden(TestAction::make('recordPayment')->table($unpaidBill))
            ->assertActionHidden(TestAction::make('cancelBill')->table($unpaidBill))
            ->mountAction(TestAction::make('recordPayment')->table($unpaidBill))
            ->assertActionNotMounted(TestAction::make('recordPayment')->table($unpaidBill));

        $this->assertSame('0.0000', (string) $unpaidBill->refresh()->paid_amount);

        /** Verify Filament 5 ActionGroup auto-hides itself when every child action is hidden for a role. */
        $fullyHiddenGroup = ActionGroup::make([
            Action::make('restrictedA')->visible(false),
            Action::make('restrictedB')->hidden(true),
        ])
            ->label('Aksi')
            ->tooltip('Aksi')
            ->icon(Heroicon::OutlinedEllipsisVertical)
            ->color('gray')
            ->dropdownPlacement('bottom-end');

        $this->assertTrue($fullyHiddenGroup->isHidden());
    }

    /**
     * Assert that a Filament Table adheres strictly to the > 2 ActionGroup vs <= 2 inline standard.
     *
     * @param  list<string>  $groupedResources
     * @param  list<string>  $inlineResources
     */
    private function assertTableConformsToActionGroupStandard(
        string $sourceClass,
        Table $table,
        array &$groupedResources,
        array &$inlineResources,
    ): void {
        $topLevelActions = array_values($table->getRecordActions());
        $flatActions = $table->getFlatRecordActions();
        $flatCount = count($flatActions);

        if ($flatCount > 2) {
            $groupedResources[] = $sourceClass;

            $this->assertCount(
                1,
                $topLevelActions,
                "{$sourceClass} has {$flatCount} record actions and must expose a single ActionGroup at the top level.",
            );
            $this->assertInstanceOf(
                ActionGroup::class,
                $topLevelActions[0],
                "{$sourceClass} has {$flatCount} record actions and must wrap them inside Filament\\Actions\\ActionGroup.",
            );

            /** @var ActionGroup $group */
            $group = $topLevelActions[0];
            $this->assertSame('Aksi', $group->getLabel(), "{$sourceClass} ActionGroup must have label 'Aksi'.");
            $this->assertSame('Aksi', $group->getTooltip(), "{$sourceClass} ActionGroup must have tooltip 'Aksi'.");
            $this->assertSame(
                Heroicon::OutlinedEllipsisVertical,
                $group->getIcon(),
                "{$sourceClass} ActionGroup must use Heroicon::OutlinedEllipsisVertical.",
            );
            $this->assertSame('gray', $group->getColor(), "{$sourceClass} ActionGroup must use color 'gray'.");
            $this->assertSame(
                'bottom-end',
                $group->getDropdownPlacement(),
                "{$sourceClass} ActionGroup must use dropdownPlacement 'bottom-end'.",
            );

            return;
        }

        $inlineResources[] = $sourceClass;
        $this->assertLessThanOrEqual(
            2,
            count($topLevelActions),
            "{$sourceClass} must have at most 2 inline top-level record actions.",
        );
    }
}
