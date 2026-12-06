<?php

declare(strict_types=1);

namespace Modules\Accounting\Services;

use App\Models\Company;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Modules\Accounting\Data\ProfitAndLossReport;
use Modules\Accounting\Data\TrialBalanceReport;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Enums\JournalStatus;
use Modules\Accounting\Enums\NormalBalance;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Models\JournalItem;

/**
 * Generates Trial Balance and Profit & Loss reports strictly from posted journals using bcmath.
 */
class FinancialReportService
{
    private const MONEY_SCALE = 4;

    /**
     * Compute the Trial Balance across all posted journal entries within the given date range.
     */
    public function getTrialBalance(
        Company $company,
        CarbonInterface|string $startDate,
        CarbonInterface|string $endDate,
    ): TrialBalanceReport {
        $start = $this->normalizeDate($startDate);
        $end = $this->normalizeDate($endDate);

        $accounts = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->orderBy('code')
            ->get();

        $postedSumsByAccount = $this->aggregatePostedItemsByAccount((int) $company->getKey(), $start, $end);

        $rows = [];
        $grandDebit = '0.0000';
        $grandCredit = '0.0000';

        foreach ($accounts as $account) {
            $totals = $postedSumsByAccount[$account->getKey()] ?? ['debit' => '0.0000', 'credit' => '0.0000'];

            if (bccomp($totals['debit'], '0.0000', self::MONEY_SCALE) === 0
                && bccomp($totals['credit'], '0.0000', self::MONEY_SCALE) === 0) {
                continue;
            }

            $endingBalance = $account->normal_balance === NormalBalance::Debit
                ? bcsub($totals['debit'], $totals['credit'], self::MONEY_SCALE)
                : bcsub($totals['credit'], $totals['debit'], self::MONEY_SCALE);

            $grandDebit = bcadd($grandDebit, $totals['debit'], self::MONEY_SCALE);
            $grandCredit = bcadd($grandCredit, $totals['credit'], self::MONEY_SCALE);

            $rows[] = [
                'account_id' => $account->getKey(),
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type,
                'normal_balance' => $account->normal_balance,
                'total_debit' => $totals['debit'],
                'total_credit' => $totals['credit'],
                'ending_balance' => $endingBalance,
            ];
        }

        return new TrialBalanceReport(
            startDate: $start,
            endDate: $end,
            rows: $rows,
            totalDebit: $grandDebit,
            totalCredit: $grandCredit,
            isBalanced: bccomp($grandDebit, $grandCredit, self::MONEY_SCALE) === 0,
        );
    }

    /**
     * Compute the Profit & Loss statement from posted revenue and expense entries in the date range, optionally filtered by Tag/Division.
     *
     * @param  int|array<int, int|string>|null  $tagId
     */
    public function getProfitAndLoss(
        Company $company,
        CarbonInterface|string $startDate,
        CarbonInterface|string $endDate,
        int|array|null $tagId = null,
    ): ProfitAndLossReport {
        $start = $this->normalizeDate($startDate);
        $end = $this->normalizeDate($endDate);
        $tagIds = $this->normalizeTagIds($tagId);

        $accounts = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->whereIn('type', [AccountType::Revenue->value, AccountType::Expense->value])
            ->orderBy('code')
            ->get();

        $postedSumsByAccount = $this->aggregatePostedItemsByAccount((int) $company->getKey(), $start, $end, $tagIds);

        $revenues = [];
        $expenses = [];
        $totalRevenue = '0.0000';
        $totalExpense = '0.0000';

        foreach ($accounts as $account) {
            $totals = $postedSumsByAccount[$account->getKey()] ?? ['debit' => '0.0000', 'credit' => '0.0000'];

            if (bccomp($totals['debit'], '0.0000', self::MONEY_SCALE) === 0
                && bccomp($totals['credit'], '0.0000', self::MONEY_SCALE) === 0) {
                continue;
            }

            if ($account->type === AccountType::Revenue) {
                $amount = bcsub($totals['credit'], $totals['debit'], self::MONEY_SCALE);
                $totalRevenue = bcadd($totalRevenue, $amount, self::MONEY_SCALE);
                $revenues[] = [
                    'account_id' => $account->getKey(),
                    'code' => $account->code,
                    'name' => $account->name,
                    'amount' => $amount,
                ];

                continue;
            }

            $amount = bcsub($totals['debit'], $totals['credit'], self::MONEY_SCALE);
            $totalExpense = bcadd($totalExpense, $amount, self::MONEY_SCALE);
            $expenses[] = [
                'account_id' => $account->getKey(),
                'code' => $account->code,
                'name' => $account->name,
                'amount' => $amount,
            ];
        }

        $netProfit = bcsub($totalRevenue, $totalExpense, self::MONEY_SCALE);

        return new ProfitAndLossReport(
            startDate: $start,
            endDate: $end,
            revenues: $revenues,
            expenses: $expenses,
            totalRevenue: $totalRevenue,
            totalExpense: $totalExpense,
            netProfit: $netProfit,
        );
    }

    /**
     * Compute the cumulative Balance Sheet (Neraca) as of the given date from posted journals.
     *
     * @return array{
     *     as_of_date: string,
     *     assets: list<array{account_id: int|null, code: string, name: string, amount: string, is_current_earnings: bool}>,
     *     liabilities: list<array{account_id: int|null, code: string, name: string, amount: string, is_current_earnings: bool}>,
     *     equity: list<array{account_id: int|null, code: string, name: string, amount: string, is_current_earnings: bool}>,
     *     current_earnings: string,
     *     total_assets: string,
     *     total_liabilities: string,
     *     total_equity: string,
     *     total_liabilities_and_equity: string,
     *     is_balanced: bool
     * }
     */
    public function getBalanceSheet(int $companyId, CarbonInterface $asOfDate): array
    {
        $asOf = $asOfDate->toDateString();

        $accounts = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->orderBy('code')
            ->get();

        $postedSumsByAccount = $this->aggregatePostedItemsUpToDate($companyId, $asOf);

        $assets = [];
        $liabilities = [];
        $equity = [];
        $totalAssets = '0.0000';
        $totalLiabilities = '0.0000';
        $equityAccountsTotal = '0.0000';
        $totalRevenue = '0.0000';
        $totalExpense = '0.0000';

        foreach ($accounts as $account) {
            $totals = $postedSumsByAccount[$account->getKey()] ?? ['debit' => '0.0000', 'credit' => '0.0000'];

            if ($account->type === AccountType::Revenue) {
                $totalRevenue = bcadd($totalRevenue, bcsub($totals['credit'], $totals['debit'], self::MONEY_SCALE), self::MONEY_SCALE);

                continue;
            }

            if ($account->type === AccountType::Expense) {
                $totalExpense = bcadd($totalExpense, bcsub($totals['debit'], $totals['credit'], self::MONEY_SCALE), self::MONEY_SCALE);

                continue;
            }

            if ($account->type === AccountType::Asset) {
                $amount = bcsub($totals['debit'], $totals['credit'], self::MONEY_SCALE);

                if (bccomp($amount, '0.0000', self::MONEY_SCALE) === 0) {
                    continue;
                }

                $totalAssets = bcadd($totalAssets, $amount, self::MONEY_SCALE);
                $assets[] = [
                    'account_id' => $account->getKey(),
                    'code' => $account->code,
                    'name' => $account->name,
                    'amount' => $amount,
                    'is_current_earnings' => false,
                ];

                continue;
            }

            if ($account->type === AccountType::Liability) {
                $amount = bcsub($totals['credit'], $totals['debit'], self::MONEY_SCALE);

                if (bccomp($amount, '0.0000', self::MONEY_SCALE) === 0) {
                    continue;
                }

                $totalLiabilities = bcadd($totalLiabilities, $amount, self::MONEY_SCALE);
                $liabilities[] = [
                    'account_id' => $account->getKey(),
                    'code' => $account->code,
                    'name' => $account->name,
                    'amount' => $amount,
                    'is_current_earnings' => false,
                ];

                continue;
            }

            if ($account->type === AccountType::Equity) {
                $amount = bcsub($totals['credit'], $totals['debit'], self::MONEY_SCALE);

                if (bccomp($amount, '0.0000', self::MONEY_SCALE) === 0) {
                    continue;
                }

                $equityAccountsTotal = bcadd($equityAccountsTotal, $amount, self::MONEY_SCALE);
                $equity[] = [
                    'account_id' => $account->getKey(),
                    'code' => $account->code,
                    'name' => $account->name,
                    'amount' => $amount,
                    'is_current_earnings' => false,
                ];
            }
        }

        $currentEarnings = bcsub($totalRevenue, $totalExpense, self::MONEY_SCALE);
        $equity[] = [
            'account_id' => null,
            'code' => '3999',
            'name' => 'Laba / Rugi Berjalan (Current Earnings)',
            'amount' => $currentEarnings,
            'is_current_earnings' => true,
        ];

        $totalEquity = bcadd($equityAccountsTotal, $currentEarnings, self::MONEY_SCALE);
        $totalLiabilitiesAndEquity = bcadd($totalLiabilities, $totalEquity, self::MONEY_SCALE);

        return [
            'as_of_date' => $asOf,
            'assets' => $assets,
            'liabilities' => $liabilities,
            'equity' => $equity,
            'current_earnings' => $currentEarnings,
            'total_assets' => $totalAssets,
            'total_liabilities' => $totalLiabilities,
            'total_equity' => $totalEquity,
            'total_liabilities_and_equity' => $totalLiabilitiesAndEquity,
            'is_balanced' => bccomp($totalAssets, $totalLiabilitiesAndEquity, self::MONEY_SCALE) === 0,
        ];
    }

    /**
     * Compute the direct-method Cash Flow Statement (Arus Kas) from posted journals in the date range.
     *
     * @return array{
     *     start_date: string,
     *     end_date: string,
     *     cash_accounts: list<array{code: string, name: string}>,
     *     opening_cash_balance: string,
     *     operating: array{items: list<array{code: string, name: string, amount: string}>, net_total: string},
     *     investing: array{items: list<array{code: string, name: string, amount: string}>, net_total: string},
     *     financing: array{items: list<array{code: string, name: string, amount: string}>, net_total: string},
     *     net_cash_change: string,
     *     closing_cash_balance: string,
     *     ledger_cash_balance: string,
     *     is_reconciled: bool
     * }
     */
    public function getCashFlowStatement(int $companyId, CarbonInterface $startDate, CarbonInterface $endDate): array
    {
        $start = $startDate->toDateString();
        $end = $endDate->toDateString();

        $accounts = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->orderBy('code')
            ->get();

        $cashAccounts = $this->resolveCashEquivalentAccounts($accounts);
        $cashAccountIds = $cashAccounts->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        $openingCashBalance = $this->sumCashBalance($companyId, $cashAccountIds, beforeDate: $start);
        $ledgerCashBalance = $this->sumCashBalance($companyId, $cashAccountIds, upToDate: $end);

        $buckets = [
            'operating' => [],
            'investing' => [],
            'financing' => [],
        ];

        if ($cashAccountIds !== []) {
            $cashJournals = Journal::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('status', JournalStatus::Posted->value)
                ->whereDate('journal_date', '>=', $start)
                ->whereDate('journal_date', '<=', $end)
                ->whereHas('items', static function ($query) use ($cashAccountIds): void {
                    $query->withoutGlobalScope('company')
                        ->whereIn('account_id', $cashAccountIds);
                })
                ->with(['items' => static function ($query): void {
                    $query->withoutGlobalScope('company')
                        ->with(['account' => static fn ($accountQuery) => $accountQuery->withoutGlobalScope('company')]);
                }])
                ->orderBy('journal_date')
                ->orderBy('id')
                ->get();

            foreach ($cashJournals as $journal) {
                $journalCashNet = '0.0000';
                $nonCashItems = [];

                foreach ($journal->items as $item) {
                    if (in_array((int) $item->account_id, $cashAccountIds, true)) {
                        $delta = bcsub((string) $item->debit, (string) $item->credit, self::MONEY_SCALE);
                        $journalCashNet = bcadd($journalCashNet, $delta, self::MONEY_SCALE);
                    } else {
                        $nonCashItems[] = $item;
                    }
                }

                /** Skip pure internal transfers between cash equivalents (e.g. Platform Wallet to Bank). */
                if (bccomp($journalCashNet, '0.0000', self::MONEY_SCALE) === 0) {
                    continue;
                }

                foreach ($nonCashItems as $counterpartItem) {
                    $counterpartAccount = $counterpartItem->account;

                    if (! $counterpartAccount instanceof Account) {
                        continue;
                    }

                    $cashImpact = bcsub((string) $counterpartItem->credit, (string) $counterpartItem->debit, self::MONEY_SCALE);

                    if (bccomp($cashImpact, '0.0000', self::MONEY_SCALE) === 0) {
                        continue;
                    }

                    $category = $this->classifyCashFlowCategory($counterpartAccount);
                    $accountId = (int) $counterpartAccount->getKey();

                    if (! isset($buckets[$category][$accountId])) {
                        $buckets[$category][$accountId] = [
                            'code' => $counterpartAccount->code,
                            'name' => $counterpartAccount->name,
                            'amount' => '0.0000',
                        ];
                    }

                    $buckets[$category][$accountId]['amount'] = bcadd(
                        $buckets[$category][$accountId]['amount'],
                        $cashImpact,
                        self::MONEY_SCALE,
                    );
                }
            }
        }

        $operating = $this->finalizeCashFlowCategory($buckets['operating']);
        $investing = $this->finalizeCashFlowCategory($buckets['investing']);
        $financing = $this->finalizeCashFlowCategory($buckets['financing']);

        $netCashChange = bcadd(
            bcadd($operating['net_total'], $investing['net_total'], self::MONEY_SCALE),
            $financing['net_total'],
            self::MONEY_SCALE,
        );
        $closingCashBalance = bcadd($openingCashBalance, $netCashChange, self::MONEY_SCALE);

        return [
            'start_date' => $start,
            'end_date' => $end,
            'cash_accounts' => $cashAccounts->map(static fn (Account $account): array => [
                'code' => $account->code,
                'name' => $account->name,
            ])->values()->all(),
            'opening_cash_balance' => $openingCashBalance,
            'operating' => $operating,
            'investing' => $investing,
            'financing' => $financing,
            'net_cash_change' => $netCashChange,
            'closing_cash_balance' => $closingCashBalance,
            'ledger_cash_balance' => $ledgerCashBalance,
            'is_reconciled' => bccomp($closingCashBalance, $ledgerCashBalance, self::MONEY_SCALE) === 0,
        ];
    }

    /**
     * Sum posted journal item debits and credits per account up to the specified inclusive date.
     *
     * @return array<int, array{debit: string, credit: string}>
     */
    private function aggregatePostedItemsUpToDate(int $companyId, string $asOfDate): array
    {
        /** @var Collection<int, JournalItem> $items */
        $items = JournalItem::query()
            ->withoutGlobalScope('company')
            ->select(['acc_journal_items.account_id', 'acc_journal_items.debit', 'acc_journal_items.credit'])
            ->join('acc_journals', 'acc_journals.id', '=', 'acc_journal_items.journal_id')
            ->where('acc_journals.company_id', $companyId)
            ->where('acc_journals.status', JournalStatus::Posted->value)
            ->whereDate('acc_journals.journal_date', '<=', $asOfDate)
            ->get();

        return $this->accumulateItemsByAccount($items);
    }

    /**
     * Identify cash and cash-equivalent accounts (1101, 1102 and their asset sub-accounts).
     *
     * @param  Collection<int, Account>  $accounts
     * @return Collection<int, Account>
     */
    private function resolveCashEquivalentAccounts(Collection $accounts): Collection
    {
        $cashRoots = $accounts->filter(static function (Account $account): bool {
            return $account->type === AccountType::Asset
                && (in_array($account->code, ['1101', '1102'], true)
                    || preg_match('/^110[12]\./', $account->code) === 1);
        });

        $cashIds = $cashRoots->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        do {
            $added = false;
            foreach ($accounts as $account) {
                if ($account->type !== AccountType::Asset || $account->parent_id === null) {
                    continue;
                }

                $accountId = (int) $account->getKey();
                if (in_array((int) $account->parent_id, $cashIds, true) && ! in_array($accountId, $cashIds, true)) {
                    $cashIds[] = $accountId;
                    $added = true;
                }
            }
        } while ($added);

        return $accounts->filter(static fn (Account $account): bool => in_array((int) $account->getKey(), $cashIds, true))->values();
    }

    /**
     * Sum net debit-minus-credit cash balance strictly before a start date or up to an inclusive date.
     *
     * @param  array<int, int>  $cashAccountIds
     */
    private function sumCashBalance(
        int $companyId,
        array $cashAccountIds,
        ?string $beforeDate = null,
        ?string $upToDate = null,
    ): string {
        if ($cashAccountIds === []) {
            return '0.0000';
        }

        $items = JournalItem::query()
            ->withoutGlobalScope('company')
            ->select(['acc_journal_items.debit', 'acc_journal_items.credit'])
            ->join('acc_journals', 'acc_journals.id', '=', 'acc_journal_items.journal_id')
            ->where('acc_journals.company_id', $companyId)
            ->where('acc_journals.status', JournalStatus::Posted->value)
            ->whereIn('acc_journal_items.account_id', $cashAccountIds)
            ->when($beforeDate !== null, static fn ($query) => $query->whereDate('acc_journals.journal_date', '<', $beforeDate))
            ->when($upToDate !== null, static fn ($query) => $query->whereDate('acc_journals.journal_date', '<=', $upToDate))
            ->get();

        $balance = '0.0000';
        foreach ($items as $item) {
            $delta = bcsub((string) $item->debit, (string) $item->credit, self::MONEY_SCALE);
            $balance = bcadd($balance, $delta, self::MONEY_SCALE);
        }

        return $balance;
    }

    /**
     * Classify a non-cash counterpart account into Operating, Investing, or Financing cash flow activities.
     */
    private function classifyCashFlowCategory(Account $account): string
    {
        $nameLower = strtolower($account->name);

        if ($account->type === AccountType::Equity) {
            return 'financing';
        }

        if ($account->type === AccountType::Liability) {
            $isLongTermDebt = str_starts_with($account->code, '22')
                || str_starts_with($account->code, '23')
                || str_contains($nameLower, 'pinjaman')
                || str_contains($nameLower, 'jangka panjang')
                || str_contains($nameLower, 'loan')
                || str_contains($nameLower, 'obligasi');

            return $isLongTermDebt ? 'financing' : 'operating';
        }

        if ($account->type === AccountType::Asset) {
            $isWorkingCapitalAsset = str_starts_with($account->code, '1104')
                || str_starts_with($account->code, '1201')
                || str_contains($nameLower, 'piutang')
                || str_contains($nameLower, 'persediaan')
                || str_contains($nameLower, 'receivable')
                || str_contains($nameLower, 'inventory');

            return $isWorkingCapitalAsset ? 'operating' : 'investing';
        }

        return 'operating';
    }

    /**
     * Sort non-zero cash flow lines by code and sum category net total using bcmath.
     *
     * @param  array<int, array{code: string, name: string, amount: string}>  $bucket
     * @return array{items: list<array{code: string, name: string, amount: string}>, net_total: string}
     */
    private function finalizeCashFlowCategory(array $bucket): array
    {
        $items = array_values(array_filter(
            $bucket,
            static fn (array $entry): bool => bccomp($entry['amount'], '0.0000', self::MONEY_SCALE) !== 0,
        ));

        usort($items, static fn (array $a, array $b): int => strcmp($a['code'], $b['code']));

        $netTotal = '0.0000';
        foreach ($items as $item) {
            $netTotal = bcadd($netTotal, $item['amount'], self::MONEY_SCALE);
        }

        return [
            'items' => $items,
            'net_total' => $netTotal,
        ];
    }

    /**
     * Sum posted journal item debits and credits per account using bcmath precision, with optional Tag/Division filtering.
     *
     * @param  list<int>  $tagIds
     * @return array<int, array{debit: string, credit: string}>
     */
    private function aggregatePostedItemsByAccount(
        int $companyId,
        string $startDate,
        string $endDate,
        array $tagIds = [],
    ): array {
        /** @var Collection<int, JournalItem> $items */
        $items = JournalItem::query()
            ->withoutGlobalScope('company')
            ->select(['acc_journal_items.account_id', 'acc_journal_items.debit', 'acc_journal_items.credit'])
            ->join('acc_journals', 'acc_journals.id', '=', 'acc_journal_items.journal_id')
            ->where('acc_journals.company_id', $companyId)
            ->where('acc_journals.status', JournalStatus::Posted->value)
            ->whereDate('acc_journals.journal_date', '>=', $startDate)
            ->whereDate('acc_journals.journal_date', '<=', $endDate)
            ->when($tagIds !== [], static function ($query) use ($companyId, $tagIds): void {
                /** Use EXISTS to avoid multiplying journal lines when multiple tags match a single journal. */
                $query->whereExists(static function ($subQuery) use ($companyId, $tagIds): void {
                    $subQuery->selectRaw('1')
                        ->from('taggables')
                        ->whereColumn('taggables.taggable_id', 'acc_journals.id')
                        ->where('taggables.taggable_type', Journal::class)
                        ->where('taggables.company_id', $companyId)
                        ->whereIn('taggables.tag_id', $tagIds);
                });
            })
            ->get();

        return $this->accumulateItemsByAccount($items);
    }

    /**
     * Normalize an optional single tag ID or list of tag IDs into a deduplicated list of positive integers.
     *
     * @param  int|array<int, int|string>|null  $tagId
     * @return list<int>
     */
    private function normalizeTagIds(int|array|null $tagId): array
    {
        if ($tagId === null) {
            return [];
        }

        $raw = is_array($tagId) ? $tagId : [$tagId];

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $raw),
            static fn (int $id): bool => $id > 0,
        )));
    }

    /**
     * Accumulate debit and credit decimal totals keyed by account_id using bcmath.
     *
     * @param  Collection<int, JournalItem>  $items
     * @return array<int, array{debit: string, credit: string}>
     */
    private function accumulateItemsByAccount(Collection $items): array
    {
        $aggregated = [];

        foreach ($items as $item) {
            $accountId = (int) $item->account_id;

            if (! isset($aggregated[$accountId])) {
                $aggregated[$accountId] = [
                    'debit' => '0.0000',
                    'credit' => '0.0000',
                ];
            }

            $aggregated[$accountId]['debit'] = bcadd($aggregated[$accountId]['debit'], (string) $item->debit, self::MONEY_SCALE);
            $aggregated[$accountId]['credit'] = bcadd($aggregated[$accountId]['credit'], (string) $item->credit, self::MONEY_SCALE);
        }

        return $aggregated;
    }

    /**
     * Normalize date inputs to Y-m-d format.
     */
    private function normalizeDate(CarbonInterface|string $date): string
    {
        return $date instanceof CarbonInterface
            ? $date->toDateString()
            : Carbon::parse($date)->toDateString();
    }
}
