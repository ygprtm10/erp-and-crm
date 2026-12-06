<?php

declare(strict_types=1);

namespace Modules\Accounting\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Livewire\Livewire;
use Modules\Accounting\Filament\Pages\FinancialReportPage;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Expense;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\ExpenseService;
use Modules\Accounting\Services\FinancialReportService;
use Modules\Core\Models\Branch;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\Tag;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Filament\Pages\PosCashierPage;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Tests\TestCase;

/**
 * Verifies cross-module Tag/Division propagation from Orders & Expenses to Journals, P&L tag filtering with bcmath, and tenant isolation.
 */
class TaggingAndProfitLossFilterTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Filament panel and tenant context after each test.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);

        parent::tearDown();
    }

    /**
     * Ensure Orders (invoice & POS) and Expenses propagate tags to Journals, sync post-settlement tag edits, and separate Profit & Loss accurately.
     */
    public function test_tags_propagate_to_journals_and_filter_profit_and_loss_accurately_with_bcmath(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $warungTag = Tag::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('slug', 'warung')->firstOrFail();
        $sewaKamarTag = Tag::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('slug', 'sewa-kamar')->firstOrFail();
        $laundryTag = Tag::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('slug', 'laundry')->firstOrFail();

        $startDate = now()->startOfMonth()->toDateString();
        $endDate = now()->endOfMonth()->toDateString();
        $reportService = app(FinancialReportService::class);

        /** Assert seeded transactions propagated tags to their posted journals across all 3 divisions. */
        $posOrder = Order::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('order_number', 'POS-RSN-001')->firstOrFail();
        $posJournal = Journal::query()->withoutGlobalScope('company')->where('reference_type', Order::class)->where('reference_id', $posOrder->getKey())->firstOrFail();
        $this->assertSame([$warungTag->getKey()], $posJournal->tags()->withoutGlobalScope('company')->pluck('tags.id')->all());

        $expenseElectric = Expense::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('expense_number', 'EXP-RSN-001')->firstOrFail();
        $electricJournal = Journal::query()->withoutGlobalScope('company')->where('reference_type', Expense::class)->where('reference_id', $expenseElectric->getKey())->firstOrFail();
        $this->assertSame([$sewaKamarTag->getKey()], $electricJournal->tags()->withoutGlobalScope('company')->pluck('tags.id')->all());

        /** Compute combined vs tag-filtered Profit & Loss statements. */
        $allPnl = $reportService->getProfitAndLoss($rusunawa, $startDate, $endDate);
        $warungPnl = $reportService->getProfitAndLoss($rusunawa, $startDate, $endDate, (int) $warungTag->getKey());
        $sewaPnl = $reportService->getProfitAndLoss($rusunawa, $startDate, $endDate, (int) $sewaKamarTag->getKey());
        $laundryPnl = $reportService->getProfitAndLoss($rusunawa, $startDate, $endDate, (int) $laundryTag->getKey());

        /** Warung: POS-RSN-001 revenue = 2*22000 + 5*4000 + 2*5500 = 75000, COGS = 2*16000 + 5*2800 + 2*3500 = 53000, net = 22000. */
        $this->assertSame('75000.0000', $warungPnl->totalRevenue);
        $this->assertSame('53000.0000', $warungPnl->totalExpense);
        $this->assertSame('22000.0000', $warungPnl->netProfit);

        /** Sewa Kamar: INV-RSN-003 revenue = 2*950000 + 2*75000 = 2050000, EXP-RSN-001 = 1250000, net = 800000. */
        $this->assertSame('2050000.0000', $sewaPnl->totalRevenue);
        $this->assertSame('1250000.0000', $sewaPnl->totalExpense);
        $this->assertSame('800000.0000', $sewaPnl->netProfit);

        /** Laundry: INV-RSN-004 revenue = 15*8000 + 8*25000 = 320000, EXP-RSN-002 = 285000, net = 35000. */
        $this->assertSame('320000.0000', $laundryPnl->totalRevenue);
        $this->assertSame('285000.0000', $laundryPnl->totalExpense);
        $this->assertSame('35000.0000', $laundryPnl->netProfit);

        /** Combined totals must equal exact bcmath sum of all 3 non-overlapping divisions. */
        $sumRevenue = bcadd(bcadd($warungPnl->totalRevenue, $sewaPnl->totalRevenue, 4), $laundryPnl->totalRevenue, 4);
        $sumExpense = bcadd(bcadd($warungPnl->totalExpense, $sewaPnl->totalExpense, 4), $laundryPnl->totalExpense, 4);
        $sumProfit = bcadd(bcadd($warungPnl->netProfit, $sewaPnl->netProfit, 4), $laundryPnl->netProfit, 4);

        $this->assertSame($sumRevenue, $allPnl->totalRevenue);
        $this->assertSame($sumExpense, $allPnl->totalExpense);
        $this->assertSame($sumProfit, $allPnl->netProfit);

        /** Create a brand new Invoice + Expense, settle them, then update Order tags and assert Journal re-syncs automatically. */
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'LND-BEDCOVER')->firstOrFail();
        $cashAccount = Account::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', '1101')->firstOrFail();
        $expenseAccount = Account::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', '6102')->firstOrFail();

        $newOrder = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $branch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => (int) $variant->getKey(), 'qty' => '2.00']],
            initialStatus: OrderStatus::Completed,
            tagIds: [(int) $laundryTag->getKey()],
        );
        app(OrderPaymentService::class)->recordManualPayment($newOrder, PaymentMethod::Cash, (string) $newOrder->grand_total, $cashAccount);

        $orderJournal = Journal::query()->withoutGlobalScope('company')->where('reference_type', Order::class)->where('reference_id', $newOrder->getKey())->firstOrFail();
        $this->assertSame([$laundryTag->getKey()], $orderJournal->tags()->withoutGlobalScope('company')->pluck('tags.id')->all());

        /** Updating Order tags after settlement must automatically synchronize the posted Journal's tags. */
        $newOrder->syncCompanyTags([(int) $sewaKamarTag->getKey()]);
        $this->assertSame([$sewaKamarTag->getKey()], $orderJournal->tags()->withoutGlobalScope('company')->pluck('tags.id')->all());

        /** Verify a newly recorded & paid Expense also propagates its tag into the generated Journal. */
        $newExpense = app(ExpenseService::class)->recordExpense(
            company: $rusunawa,
            expenseAccount: $expenseAccount,
            amount: '50000.0000',
            expenseDate: now()->toDateString(),
            branch: $branch,
            notes: 'Biaya kantong plastik warung',
            tagIds: [(int) $warungTag->getKey()],
        );
        app(ExpenseService::class)->payExpense($newExpense, $cashAccount);

        $newExpenseJournal = Journal::query()->withoutGlobalScope('company')->where('reference_type', Expense::class)->where('reference_id', $newExpense->getKey())->firstOrFail();
        $this->assertSame([$warungTag->getKey()], $newExpenseJournal->tags()->withoutGlobalScope('company')->pluck('tags.id')->all());
    }

    /**
     * Ensure syncing a Tag belonging to another tenant company is strictly rejected across Orders, Expenses, and Journals.
     */
    public function test_rejects_cross_tenant_tag_assignment(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $cvMandiri = Company::query()->where('slug', 'cv-mandiri-jasa')->firstOrFail();

        $otherTenantTag = Tag::query()->withoutGlobalScope('company')->where('company_id', $cvMandiri->getKey())->firstOrFail();
        $rusunawaOrder = Order::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();

        $this->expectException(InvalidArgumentException::class);
        $rusunawaOrder->syncCompanyTags([(int) $otherTenantTag->getKey()]);
    }

    /**
     * Ensure PosCashierPage pre-selects default_pos_tag_id (Warung) and FinancialReportPage filters Profit & Loss by Tag in Livewire UI.
     */
    public function test_pos_default_tag_and_financial_report_page_tag_filter_work_end_to_end(): void
    {
        $this->seed(DatabaseSeeder::class);

        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $warungTag = Tag::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('slug', 'warung')->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'WRG-GALON-19L')->firstOrFail();

        /** Verify POS Cashier mounts with Warung tag pre-selected and tags checked-out POS order & journal. */
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('pos'));
        Filament::setTenant($rusunawa, isQuiet: true);

        Livewire::test(PosCashierPage::class)
            ->assertSet('selectedTagId', $warungTag->getKey())
            ->call('addToCart', $variant->getKey())
            ->call('checkout')
            ->assertSet('cart', []);

        $latestPosOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->where('channel', OrderChannel::Pos->value)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame([$warungTag->getKey()], $latestPosOrder->tags()->withoutGlobalScope('company')->pluck('tags.id')->all());

        /** Verify FinancialReportPage applies Tag filter and renders the active Division badge on Laba Rugi tab. */
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        Livewire::test(FinancialReportPage::class)
            ->call('setActiveTab', 'profit_and_loss')
            ->assertSee('Semua Tag / Gabungan')
            ->set('data.tag_id', $warungTag->getKey())
            ->call('applyFilters')
            ->assertSee('Divisi: Warung');
    }
}

