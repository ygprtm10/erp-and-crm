<?php

declare(strict_types=1);

namespace Modules\Accounting\Tests\Unit;

use App\Models\Company;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Actions\SeedDefaultAccountsAction;
use Modules\Accounting\Enums\ExpenseStatus;
use Modules\Accounting\Enums\JournalStatus;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Expense;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Services\ExpenseService;
use Tests\TestCase;

/**
 * Unit tests verifying automatic journal posting from ExpensePaid events.
 */
class ExpenseAndWithdrawalJournalTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure paying an expense triggers ExpensePaid and posts a balanced Debit Expense / Credit Cash journal.
     */
    public function test_paying_expense_automatically_posts_balanced_journal_and_blocks_double_payment(): void
    {
        /** Arrange a company with default COA and one unpaid expense. */
        $company = Company::factory()->create();
        $staff = User::factory()->create();
        $accounts = app(SeedDefaultAccountsAction::class)->execute($company)->keyBy('code');

        /** @var Account $cash */
        $cash = $accounts->get('1101');
        /** @var Account $opExpense */
        $opExpense = $accounts->get('6102');

        $expenseService = app(ExpenseService::class);
        $expense = $expenseService->recordExpense(
            company: $company,
            expenseAccount: $opExpense,
            amount: '350000.5000',
            expenseDate: '2026-11-27',
            notes: 'Office stationery',
        );

        $this->assertSame(ExpenseStatus::Unpaid, $expense->status);

        /** Act by settling the expense from Kas (1101). */
        $paidExpense = $expenseService->payExpense($expense, $cash, $staff);

        $journal = Journal::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('reference_type', Expense::class)
            ->where('reference_id', $paidExpense->getKey())
            ->with('items')
            ->firstOrFail();

        $itemsByAccount = $journal->items->keyBy('account_id');

        /** Assert ExpensePaid listener posted Debit 6102 and Credit 1101 accurately. */
        $this->assertSame(ExpenseStatus::Paid, $paidExpense->status);
        $this->assertSame(JournalStatus::Posted, $journal->status);
        $this->assertSame('350000.5000', $itemsByAccount->get($opExpense->getKey())->debit);
        $this->assertSame('350000.5000', $itemsByAccount->get($cash->getKey())->credit);

        /** Assert paying an already paid expense throws DomainException. */
        $this->expectException(DomainException::class);
        $expenseService->payExpense($paidExpense, $cash, $staff);
    }
}
