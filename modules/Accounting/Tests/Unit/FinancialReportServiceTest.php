<?php

declare(strict_types=1);

namespace Modules\Accounting\Tests\Unit;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Accounting\Actions\SeedDefaultAccountsAction;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Enums\NormalBalance;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Services\FinancialReportService;
use Modules\Accounting\Services\JournalPostingService;
use Tests\TestCase;

/**
 * Unit tests verifying Trial Balance and Profit & Loss accuracy, date filtering, and bcmath precision.
 */
class FinancialReportServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure Trial Balance and Profit & Loss aggregate strictly posted in-range journals using bcmath.
     */
    public function test_computes_accurate_trial_balance_and_profit_and_loss_ignoring_draft_and_other_tenants(): void
    {
        /** Arrange two isolated companies with seeded COA accounts. */
        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();

        $coaA = app(SeedDefaultAccountsAction::class)->execute($companyA)->keyBy('code');
        $coaB = app(SeedDefaultAccountsAction::class)->execute($companyB)->keyBy('code');

        $journalService = app(JournalPostingService::class);
        $reportService = app(FinancialReportService::class);

        /** Posted sales revenue in range: 1,250,000.7500 */
        $journalService->createAndPostJournal(
            company: $companyA,
            journalDate: '2026-11-10',
            description: 'Sales revenue',
            items: [
                ['account_id' => $coaA->get('1101')->getKey(), 'debit' => '1250000.7500'],
                ['account_id' => $coaA->get('4101')->getKey(), 'credit' => '1250000.7500'],
            ],
        );

        /** Posted COGS + Operational expense in range: 400,000.2500 + 150,000.0000 = 550,000.2500 */
        $journalService->createAndPostJournal(
            company: $companyA,
            journalDate: '2026-11-15',
            description: 'COGS & Expense',
            items: [
                ['account_id' => $coaA->get('5101')->getKey(), 'debit' => '400000.2500'],
                ['account_id' => $coaA->get('6102')->getKey(), 'debit' => '150000.0000'],
                ['account_id' => $coaA->get('1101')->getKey(), 'credit' => '550000.2500'],
            ],
        );

        /** Draft journal (MUST be ignored by reports). */
        $journalService->createDraftJournal(
            company: $companyA,
            journalDate: '2026-11-18',
            description: 'Draft revenue',
            items: [
                ['account_id' => $coaA->get('1101')->getKey(), 'debit' => '999999.0000'],
                ['account_id' => $coaA->get('4101')->getKey(), 'credit' => '999999.0000'],
            ],
        );

        /** Posted journal outside date range (MUST be ignored). */
        $journalService->createAndPostJournal(
            company: $companyA,
            journalDate: '2026-10-31',
            description: 'Prior month revenue',
            items: [
                ['account_id' => $coaA->get('1101')->getKey(), 'debit' => '500000.0000'],
                ['account_id' => $coaA->get('4101')->getKey(), 'credit' => '500000.0000'],
            ],
        );

        /** Posted journal for Company B (MUST NOT leak into Company A). */
        $journalService->createAndPostJournal(
            company: $companyB,
            journalDate: '2026-11-12',
            description: 'Company B revenue',
            items: [
                ['account_id' => $coaB->get('1101')->getKey(), 'debit' => '800000.0000'],
                ['account_id' => $coaB->get('4101')->getKey(), 'credit' => '800000.0000'],
            ],
        );

        /** Act by generating both financial statements for November 2026. */
        $trialBalance = $reportService->getTrialBalance($companyA, '2026-11-01', '2026-11-30');
        $profitAndLoss = $reportService->getProfitAndLoss($companyA, '2026-11-01', '2026-11-30');

        /** Assert exact balanced Trial Balance and Profit & Loss calculations. */
        $this->assertTrue($trialBalance->isBalanced);
        $this->assertSame('1800001.0000', $trialBalance->totalDebit);
        $this->assertSame('1800001.0000', $trialBalance->totalCredit);

        $cashRow = collect($trialBalance->rows)->firstWhere('code', '1101');
        $this->assertSame('700000.5000', $cashRow['ending_balance']);

        $this->assertSame('1250000.7500', $profitAndLoss->totalRevenue);
        $this->assertSame('550000.2500', $profitAndLoss->totalExpense);
        $this->assertSame('700000.5000', $profitAndLoss->netProfit);
    }

    /**
     * Ensure Balance Sheet verifies Assets === Liabilities + Equity (including Current Earnings) using bcmath.
     */
    public function test_balance_sheet_verifies_accounting_equation_with_capital_sales_cogs_expense_and_payroll(): void
    {
        $company = Company::factory()->create();
        $otherCompany = Company::factory()->create();

        $coa = app(SeedDefaultAccountsAction::class)->execute($company)->keyBy('code');
        $otherCoa = app(SeedDefaultAccountsAction::class)->execute($otherCompany)->keyBy('code');

        $equipment = Account::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => '1501',
            'name' => 'Peralatan Toko',
            'type' => AccountType::Asset,
            'normal_balance' => NormalBalance::Debit,
            'is_system' => false,
        ]);

        $journalService = app(JournalPostingService::class);
        $reportService = app(FinancialReportService::class);

        /** 1. Owner capital 10,000,000 into Bank 1102. */
        $journalService->createAndPostJournal($company, '2026-11-01', 'Modal awal', [
            ['account_id' => $coa->get('1102')->getKey(), 'debit' => '10000000.0000'],
            ['account_id' => $coa->get('3101')->getKey(), 'credit' => '10000000.0000'],
        ]);

        /** 2. Purchase inventory on credit: Inventory 1201 +1,500,000, Utang Usaha 2101 +1,500,000. */
        $journalService->createAndPostJournal($company, '2026-11-02', 'Beli persediaan kredit', [
            ['account_id' => $coa->get('1201')->getKey(), 'debit' => '1500000.0000'],
            ['account_id' => $coa->get('2101')->getKey(), 'credit' => '1500000.0000'],
        ]);

        /** 3. Buy equipment 2,000,000 from Bank 1102. */
        $journalService->createAndPostJournal($company, '2026-11-05', 'Beli peralatan', [
            ['account_id' => $equipment->getKey(), 'debit' => '2000000.0000'],
            ['account_id' => $coa->get('1102')->getKey(), 'credit' => '2000000.0000'],
        ]);

        /** 4. Sales 3,500,000 (Cash 1101) & COGS 1,200,000 (Inventory 1201). */
        $journalService->createAndPostJournal($company, '2026-11-10', 'Penjualan + HPP', [
            ['account_id' => $coa->get('1101')->getKey(), 'debit' => '3500000.0000'],
            ['account_id' => $coa->get('4101')->getKey(), 'credit' => '3500000.0000'],
            ['account_id' => $coa->get('5101')->getKey(), 'debit' => '1200000.0000'],
            ['account_id' => $coa->get('1201')->getKey(), 'credit' => '1200000.0000'],
        ]);

        /** 5. Operational expense 400,000 (Cash 1101). */
        $journalService->createAndPostJournal($company, '2026-11-12', 'Biaya operasional', [
            ['account_id' => $coa->get('6102')->getKey(), 'debit' => '400000.0000'],
            ['account_id' => $coa->get('1101')->getKey(), 'credit' => '400000.0000'],
        ]);

        /** 6. Payroll 1,000,000 (Bank 900,000 + PPh 21 payable 100,000). */
        $journalService->createAndPostJournal($company, '2026-11-25', 'Payroll November', [
            ['account_id' => $coa->get('6101')->getKey(), 'debit' => '1000000.0000'],
            ['account_id' => $coa->get('1102')->getKey(), 'credit' => '900000.0000'],
            ['account_id' => $coa->get('2102')->getKey(), 'credit' => '100000.0000'],
        ]);

        /** Draft and other-company entries MUST be excluded. */
        $journalService->createDraftJournal($company, '2026-11-26', 'Draft entry', [
            ['account_id' => $coa->get('1101')->getKey(), 'debit' => '5000000.0000'],
            ['account_id' => $coa->get('4101')->getKey(), 'credit' => '5000000.0000'],
        ]);
        $journalService->createAndPostJournal($otherCompany, '2026-11-10', 'Other tenant', [
            ['account_id' => $otherCoa->get('1101')->getKey(), 'debit' => '9000000.0000'],
            ['account_id' => $otherCoa->get('3101')->getKey(), 'credit' => '9000000.0000'],
        ]);

        $balanceSheet = $reportService->getBalanceSheet((int) $company->getKey(), Carbon::parse('2026-11-30'));

        $this->assertTrue($balanceSheet['is_balanced']);
        $this->assertSame('900000.0000', $balanceSheet['current_earnings']);
        $this->assertSame('1600000.0000', $balanceSheet['total_liabilities']);
        $this->assertSame('10900000.0000', $balanceSheet['total_equity']);
        $this->assertSame('12500000.0000', $balanceSheet['total_assets']);
        $this->assertSame($balanceSheet['total_assets'], $balanceSheet['total_liabilities_and_equity']);
    }

    /**
     * Ensure Cash Flow Statement separates Operating/Investing/Financing activities and reconciles opening to closing cash.
     */
    public function test_cash_flow_statement_categorizes_operating_investing_financing_and_reconciles(): void
    {
        $company = Company::factory()->create();
        $coa = app(SeedDefaultAccountsAction::class)->execute($company)->keyBy('code');

        $equipment = Account::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => '1501',
            'name' => 'Mesin & Peralatan',
            'type' => AccountType::Asset,
            'normal_balance' => NormalBalance::Debit,
            'is_system' => false,
        ]);
        $bankLoan = Account::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => '2201',
            'name' => 'Pinjaman Bank Jangka Panjang',
            'type' => AccountType::Liability,
            'normal_balance' => NormalBalance::Credit,
            'is_system' => false,
        ]);

        $journalService = app(JournalPostingService::class);
        $reportService = app(FinancialReportService::class);

        /** Opening balance prior to Nov 1: Capital 10,000,000 into Bank 1102. */
        $journalService->createAndPostJournal($company, '2026-10-20', 'Modal awal Oktober', [
            ['account_id' => $coa->get('1102')->getKey(), 'debit' => '10000000.0000'],
            ['account_id' => $coa->get('3101')->getKey(), 'credit' => '10000000.0000'],
        ]);

        /** Internal cash transfer Bank 1102 -> Kas 1101 (net cash change = 0). */
        $journalService->createAndPostJournal($company, '2026-11-02', 'Tarik tunai ke kasir', [
            ['account_id' => $coa->get('1101')->getKey(), 'debit' => '1000000.0000'],
            ['account_id' => $coa->get('1102')->getKey(), 'credit' => '1000000.0000'],
        ]);

        /** Operating inflow: Sales +3,500,000. */
        $journalService->createAndPostJournal($company, '2026-11-05', 'Penjualan tunai', [
            ['account_id' => $coa->get('1101')->getKey(), 'debit' => '3500000.0000'],
            ['account_id' => $coa->get('4101')->getKey(), 'credit' => '3500000.0000'],
        ]);

        /** Operating outflow: Expense -400,000 & Payroll -900,000 (with PPh21 payable 100,000). */
        $journalService->createAndPostJournal($company, '2026-11-10', 'Biaya operasional', [
            ['account_id' => $coa->get('6102')->getKey(), 'debit' => '400000.0000'],
            ['account_id' => $coa->get('1101')->getKey(), 'credit' => '400000.0000'],
        ]);
        $journalService->createAndPostJournal($company, '2026-11-25', 'Pembayaran gaji', [
            ['account_id' => $coa->get('6101')->getKey(), 'debit' => '1000000.0000'],
            ['account_id' => $coa->get('1102')->getKey(), 'credit' => '900000.0000'],
            ['account_id' => $coa->get('2102')->getKey(), 'credit' => '100000.0000'],
        ]);

        /** Investing outflow: Equipment -2,000,000. */
        $journalService->createAndPostJournal($company, '2026-11-15', 'Beli mesin', [
            ['account_id' => $equipment->getKey(), 'debit' => '2000000.0000'],
            ['account_id' => $coa->get('1102')->getKey(), 'credit' => '2000000.0000'],
        ]);

        /** Financing inflow: Long-term loan +5,000,000. */
        $journalService->createAndPostJournal($company, '2026-11-20', 'Pencairan pinjaman bank', [
            ['account_id' => $coa->get('1102')->getKey(), 'debit' => '5000000.0000'],
            ['account_id' => $bankLoan->getKey(), 'credit' => '5000000.0000'],
        ]);

        $cashFlow = $reportService->getCashFlowStatement(
            companyId: (int) $company->getKey(),
            startDate: Carbon::parse('2026-11-01'),
            endDate: Carbon::parse('2026-11-30'),
        );

        $this->assertTrue($cashFlow['is_reconciled']);
        $this->assertSame('10000000.0000', $cashFlow['opening_cash_balance']);
        $this->assertSame('2200000.0000', $cashFlow['operating']['net_total']);
        $this->assertSame('-2000000.0000', $cashFlow['investing']['net_total']);
        $this->assertSame('5000000.0000', $cashFlow['financing']['net_total']);
        $this->assertSame('5200000.0000', $cashFlow['net_cash_change']);
        $this->assertSame('15200000.0000', $cashFlow['closing_cash_balance']);
        $this->assertSame('15200000.0000', $cashFlow['ledger_cash_balance']);
    }
}
