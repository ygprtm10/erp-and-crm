<?php

declare(strict_types=1);

namespace Modules\Accounting\Database\Seeders;

use App\Models\Company;
use Illuminate\Database\Seeder;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Expense;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\DefaultChartOfAccountsProvisioner;
use Modules\Accounting\Services\ExpenseService;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Product;
use Modules\Core\Models\Tag;
use Modules\Platform\Models\CompanyBankAccount;

/**
 * Idempotently seeds default COA, product account links, opening capital journal, and realistic expenses for accounting-enabled companies.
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

        $coaProvisioner = app(DefaultChartOfAccountsProvisioner::class);
        $journalPostingService = app(JournalPostingService::class);
        $expenseService = app(ExpenseService::class);

        $companies = Company::query()->orderBy('id')->get();

        foreach ($companies as $company) {
            if (! $company->hasActiveModule('accounting')) {
                continue;
            }

            $this->seedCompanyAccounting($company, $coaProvisioner, $journalPostingService, $expenseService);
        }
    }

    /**
     * Provision standard COA, product accounting links, opening equity journal, and paid operational expenses for one tenant.
     */
    private function seedCompanyAccounting(
        Company $company,
        DefaultChartOfAccountsProvisioner $coaProvisioner,
        JournalPostingService $journalPostingService,
        ExpenseService $expenseService,
    ): void {
        $companyId = (int) $company->getKey();
        $accounts = $coaProvisioner->provisionAndReturn($company)->keyBy('code');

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
                description: "Modal awal {$company->name}",
                items: [
                    [
                        'account_id' => $bankAccount->getKey(),
                        'debit' => '25000000.0000',
                        'credit' => '0.0000',
                        'memo' => 'Setoran modal awal ke Bank',
                    ],
                    [
                        'account_id' => $equityAccount->getKey(),
                        'debit' => '0.0000',
                        'credit' => '25000000.0000',
                        'memo' => 'Modal pemilik usaha',
                    ],
                ],
                branch: $mainBranch,
                journalNumber: 'JRN-SEED-001',
            );
        }

        if ($company->slug === 'rusunawa-sejahtera') {
            $this->seedExpenseOnce(
                company: $company,
                expenseService: $expenseService,
                expenseAccount: $operationalExpenseAccount,
                paymentAccount: $bankAccount,
                branch: $mainBranch,
                expenseNumber: 'EXP-RSN-001',
                amount: '1250000.0000',
                notes: 'Biaya Listrik Rusun',
                tagSlugs: ['sewa-kamar'],
            );

            $this->seedExpenseOnce(
                company: $company,
                expenseService: $expenseService,
                expenseAccount: $operationalExpenseAccount,
                paymentAccount: $cashAccount,
                branch: $mainBranch,
                expenseNumber: 'EXP-RSN-002',
                amount: '285000.0000',
                notes: 'Pembelian Deterjen',
                tagSlugs: ['laundry'],
            );

            return;
        }

        $defaultTagSlugs = match ($company->slug) {
            'toko-maju' => ['retail'],
            'cv-mandiri-jasa' => ['jasa'],
            default => [],
        };

        $this->seedExpenseOnce(
            company: $company,
            expenseService: $expenseService,
            expenseAccount: $operationalExpenseAccount,
            paymentAccount: $cashAccount,
            branch: $mainBranch,
            expenseNumber: 'EXP-SEED-001',
            amount: '500000.0000',
            notes: "Biaya operasional bulanan {$company->name}",
            tagSlugs: $defaultTagSlugs,
        );
    }

    /**
     * Record and settle a seeded operational expense idempotently so ExpensePaid posts its tagged journal once.
     *
     * @param  list<string>  $tagSlugs
     */
    private function seedExpenseOnce(
        Company $company,
        ExpenseService $expenseService,
        Account $expenseAccount,
        Account $paymentAccount,
        ?Branch $branch,
        string $expenseNumber,
        string $amount,
        string $notes,
        array $tagSlugs = [],
    ): void {
        $exists = Expense::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('expense_number', $expenseNumber)
            ->exists();

        if ($exists) {
            return;
        }

        $tagIds = $tagSlugs !== []
            ? Tag::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->whereIn('slug', $tagSlugs)
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all()
            : [];

        $expense = $expenseService->recordExpense(
            company: $company,
            expenseAccount: $expenseAccount,
            amount: $amount,
            expenseDate: now()->toDateString(),
            branch: $branch,
            notes: $notes,
            expenseNumber: $expenseNumber,
            tagIds: $tagIds,
        );

        $expenseService->payExpense($expense, $paymentAccount);
    }
}
