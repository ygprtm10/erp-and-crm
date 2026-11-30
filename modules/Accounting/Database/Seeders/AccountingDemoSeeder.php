<?php

declare(strict_types=1);

namespace Modules\Accounting\Database\Seeders;

use App\Models\Company;
use Illuminate\Database\Seeder;
use Modules\Accounting\Actions\SeedDefaultAccountsAction;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Expense;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\ExpenseService;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Product;
use Modules\Platform\Models\CompanyBankAccount;

/**
 * Idempotently seeds default COA, product account links, opening capital journal, and sample expense for all accounting-enabled companies.
 */
class AccountingDemoSeeder extends Seeder
{
    /**
     * Run the database seeds strictly in local and testing environments.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $seedAccountsAction = app(SeedDefaultAccountsAction::class);
        $journalPostingService = app(JournalPostingService::class);
        $expenseService = app(ExpenseService::class);

        $companies = Company::query()->orderBy('id')->get();

        foreach ($companies as $company) {
            if (! $company->hasActiveModule('accounting')) {
                continue;
            }

            $this->seedCompanyAccounting($company, $seedAccountsAction, $journalPostingService, $expenseService);
        }
    }

    /**
     * Provision standard COA, product accounting links, opening equity journal, and one paid utility expense for one tenant.
     */
    private function seedCompanyAccounting(
        Company $company,
        SeedDefaultAccountsAction $seedAccountsAction,
        JournalPostingService $journalPostingService,
        ExpenseService $expenseService,
    ): void {
        $companyId = (int) $company->getKey();
        $accounts = $seedAccountsAction->execute($company)->keyBy('code');

        /** @var Account $cashAccount */
        $cashAccount = $accounts->get('1101');
        /** @var Account $bankAccount */
        $bankAccount = $accounts->get('1102');
        /** @var Account $inventoryAccount */
        $inventoryAccount = $accounts->get('1201');
        /** @var Account $equityAccount */
        $equityAccount = $accounts->get('3101');
        /** @var Account $incomeAccount */
        $incomeAccount = $accounts->get('4101');
        /** @var Account $cogsAccount */
        $cogsAccount = $accounts->get('5101');
        /** @var Account $operationalExpenseAccount */
        $operationalExpenseAccount = $accounts->get('6102');

        /** Map all catalog products for this company to standard Revenue, COGS, and Inventory accounts. */
        Product::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->update([
                'income_account_id' => $incomeAccount->getKey(),
                'cogs_account_id' => $cogsAccount->getKey(),
                'inventory_account_id' => $inventoryAccount->getKey(),
            ]);

        /** Map unlinked manual payment receiving methods to the tenant's Bank (1102) ledger account. */
        CompanyBankAccount::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->whereNull('accounting_account_id')
            ->update([
                'accounting_account_id' => $bankAccount->getKey(),
            ]);

        $mainBranch = Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->orderByDesc('is_main')
            ->orderBy('id')
            ->first();

        /** Create and post opening equity journal once for idempotency. */
        $openingJournalExists = Journal::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('journal_number', 'JRN-SEED-001')
            ->exists();

        if (! $openingJournalExists) {
            $journalPostingService->createAndPostJournal(
                company: $company,
                journalDate: now()->startOfMonth()->toDateString(),
                description: "Opening capital deposit for {$company->name}",
                items: [
                    [
                        'account_id' => $bankAccount->getKey(),
                        'debit' => '25000000.0000',
                        'credit' => '0.0000',
                        'memo' => 'Initial capital deposited to Bank',
                    ],
                    [
                        'account_id' => $equityAccount->getKey(),
                        'debit' => '0.0000',
                        'credit' => '25000000.0000',
                        'memo' => 'Owner capital equity',
                    ],
                ],
                branch: $mainBranch,
                journalNumber: 'JRN-SEED-001',
            );
        }

        /** Create and settle one operational expense once so ExpensePaid posts automatically. */
        $seedExpenseExists = Expense::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('expense_number', 'EXP-SEED-001')
            ->exists();

        if (! $seedExpenseExists) {
            $expense = $expenseService->recordExpense(
                company: $company,
                expenseAccount: $operationalExpenseAccount,
                amount: '500000.0000',
                expenseDate: now()->toDateString(),
                branch: $mainBranch,
                notes: "Monthly operational utility for {$company->name}",
                expenseNumber: 'EXP-SEED-001',
            );

            $expenseService->payExpense($expense, $cashAccount);
        }
    }
}
