<?php

declare(strict_types=1);

namespace Modules\Accounting\Services;

use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Accounting\Enums\JournalStatus;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Models\JournalItem;
use Modules\Core\Models\Branch;

/**
 * Manages real-time Cash & Bank balances, inter-account transfers, receipts, disbursements, and running-balance mutations via bcmath.
 */
class CashBankService
{
    private const MONEY_SCALE = 4;

    /**
     * Inject JournalPostingService for balanced double-entry cash/bank journal postings.
     */
    public function __construct(
        private readonly JournalPostingService $journalPostingService,
    ) {}

    /**
     * Compute real-time balances for all Cash & Bank accounts belonging to a company using bcmath.
     *
     * @return array{
     *     accounts: list<array{
     *         account_id: int,
     *         code: string,
     *         name: string,
     *         balance: string,
     *         formatted_balance: string,
     *         is_negative: bool
     *     }>,
     *     total_balance: string,
     *     formatted_total_balance: string
     * }
     */
    public function getAccountBalances(Company $company, ?CarbonInterface $asOfDate = null): array
    {
        $companyId = (int) $company->getKey();
        $asOfString = $asOfDate?->toDateString();

        $cashAccounts = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('is_cash_bank', true)
            ->orderBy('code')
            ->get();

        if ($cashAccounts->isEmpty()) {
            return [
                'accounts' => [],
                'total_balance' => '0.0000',
                'formatted_total_balance' => $this->formatRupiah('0.0000'),
            ];
        }

        $accountIds = $cashAccounts->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        $items = JournalItem::query()
            ->withoutGlobalScope('company')
            ->select(['acc_journal_items.account_id', 'acc_journal_items.debit', 'acc_journal_items.credit'])
            ->join('acc_journals', 'acc_journals.id', '=', 'acc_journal_items.journal_id')
            ->where('acc_journals.company_id', $companyId)
            ->where('acc_journals.status', JournalStatus::Posted->value)
            ->whereIn('acc_journal_items.account_id', $accountIds)
            ->when($asOfString !== null, static fn ($q) => $q->whereDate('acc_journals.journal_date', '<=', $asOfString))
            ->get();

        $balancesByAccount = [];
        foreach ($items as $item) {
            $id = (int) $item->account_id;
            $delta = bcsub((string) $item->debit, (string) $item->credit, self::MONEY_SCALE);
            $balancesByAccount[$id] = bcadd($balancesByAccount[$id] ?? '0.0000', $delta, self::MONEY_SCALE);
        }

        $rows = [];
        $totalBalance = '0.0000';

        foreach ($cashAccounts as $account) {
            $accountId = (int) $account->getKey();
            $balance = $balancesByAccount[$accountId] ?? '0.0000';
            $totalBalance = bcadd($totalBalance, $balance, self::MONEY_SCALE);

            $rows[] = [
                'account_id' => $accountId,
                'code' => $account->code,
                'name' => $account->name,
                'balance' => $balance,
                'formatted_balance' => $this->formatRupiah($balance),
                'is_negative' => bccomp($balance, '0.0000', self::MONEY_SCALE) < 0,
            ];
        }

        return [
            'accounts' => $rows,
            'total_balance' => $totalBalance,
            'formatted_total_balance' => $this->formatRupiah($totalBalance),
        ];
    }

    /**
     * Transfer funds atomically between two distinct tenant Cash & Bank accounts (Debit destination, Credit source).
     *
     * @param  array<int, int|string>  $tagIds
     */
    public function transferFunds(
        Company $company,
        ?User $actor,
        int $fromAccountId,
        int $toAccountId,
        string $amount,
        CarbonInterface $date,
        ?string $reference = null,
        ?string $notes = null,
        array $tagIds = [],
    ): Journal {
        if ($fromAccountId === $toAccountId) {
            throw new InvalidArgumentException('Akun asal dan akun tujuan transfer tidak boleh sama.');
        }

        $normalizedAmount = $this->normalizePositiveAmount($amount);

        return DB::transaction(function () use (
            $company,
            $actor,
            $fromAccountId,
            $toAccountId,
            $normalizedAmount,
            $date,
            $reference,
            $notes,
            $tagIds,
        ): Journal {
            /** Lock both accounts in deterministic ID order to avoid deadlocks. */
            $orderedIds = [$fromAccountId, $toAccountId];
            sort($orderedIds);

            $lockedAccounts = Account::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->where('is_cash_bank', true)
                ->whereIn('id', $orderedIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $fromAccount = $lockedAccounts->get($fromAccountId);
            $toAccount = $lockedAccounts->get($toAccountId);

            if (! $fromAccount instanceof Account || ! $toAccount instanceof Account) {
                throw new InvalidArgumentException('Kedua akun transfer harus merupakan akun Kas & Bank milik perusahaan ini.');
            }

            $desc = "Transfer Kas & Bank: {$fromAccount->name} -> {$toAccount->name}";
            if (filled($reference)) {
                $desc .= ' (Ref: '.trim((string) $reference).')';
            }
            if (filled($notes)) {
                $desc .= ' — '.trim((string) $notes);
            }

            $mainBranch = $this->resolveMainBranch($company);

            return $this->journalPostingService->createAndPostJournal(
                company: $company,
                journalDate: $date->toDateString(),
                description: $desc,
                items: [
                    [
                        'account_id' => (int) $toAccount->getKey(),
                        'debit' => $normalizedAmount,
                        'credit' => '0.0000',
                        'memo' => 'Transfer masuk dari '.$fromAccount->name,
                    ],
                    [
                        'account_id' => (int) $fromAccount->getKey(),
                        'debit' => '0.0000',
                        'credit' => $normalizedAmount,
                        'memo' => 'Transfer keluar ke '.$toAccount->name,
                    ],
                ],
                branch: $mainBranch,
                createdBy: $actor,
                tagIds: $tagIds,
            );
        });
    }

    /**
     * Record incoming money into a Cash & Bank account against a contra COA account (Debit Cash/Bank, Credit Contra).
     *
     * @param  array<int, int|string>  $tagIds
     */
    public function receiveMoney(
        Company $company,
        ?User $actor,
        int $cashAccountId,
        int $contraAccountId,
        string $amount,
        CarbonInterface $date,
        ?string $reference = null,
        ?string $notes = null,
        array $tagIds = [],
    ): Journal {
        if ($cashAccountId === $contraAccountId) {
            throw new InvalidArgumentException('Akun Kas/Bank dan akun lawan tidak boleh sama.');
        }

        $normalizedAmount = $this->normalizePositiveAmount($amount);

        return DB::transaction(function () use (
            $company,
            $actor,
            $cashAccountId,
            $contraAccountId,
            $normalizedAmount,
            $date,
            $reference,
            $notes,
            $tagIds,
        ): Journal {
            $cashAccount = Account::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->where('is_cash_bank', true)
                ->whereKey($cashAccountId)
                ->lockForUpdate()
                ->first();

            if (! $cashAccount instanceof Account) {
                throw new InvalidArgumentException('Akun penerima harus merupakan akun Kas & Bank milik perusahaan ini.');
            }

            $contraAccount = Account::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->whereKey($contraAccountId)
                ->first();

            if (! $contraAccount instanceof Account) {
                throw new InvalidArgumentException('Akun lawan tidak valid atau tidak dimiliki perusahaan ini.');
            }

            $desc = "Terima Uang ke {$cashAccount->name} ({$contraAccount->name})";
            if (filled($reference)) {
                $desc .= ' [Ref: '.trim((string) $reference).']';
            }
            if (filled($notes)) {
                $desc .= ' — '.trim((string) $notes);
            }

            return $this->journalPostingService->createAndPostJournal(
                company: $company,
                journalDate: $date->toDateString(),
                description: $desc,
                items: [
                    [
                        'account_id' => (int) $cashAccount->getKey(),
                        'debit' => $normalizedAmount,
                        'credit' => '0.0000',
                        'memo' => $notes ?? 'Penerimaan kas/bank',
                    ],
                    [
                        'account_id' => (int) $contraAccount->getKey(),
                        'debit' => '0.0000',
                        'credit' => $normalizedAmount,
                        'memo' => 'Sumber dana: '.$contraAccount->name,
                    ],
                ],
                branch: $this->resolveMainBranch($company),
                createdBy: $actor,
                tagIds: $tagIds,
            );
        });
    }

    /**
     * Record outgoing money from a Cash & Bank account against a contra COA account (Debit Contra, Credit Cash/Bank).
     *
     * @param  array<int, int|string>  $tagIds
     */
    public function spendMoney(
        Company $company,
        ?User $actor,
        int $cashAccountId,
        int $contraAccountId,
        string $amount,
        CarbonInterface $date,
        ?string $reference = null,
        ?string $notes = null,
        array $tagIds = [],
    ): Journal {
        if ($cashAccountId === $contraAccountId) {
            throw new InvalidArgumentException('Akun Kas/Bank dan akun lawan tidak boleh sama.');
        }

        $normalizedAmount = $this->normalizePositiveAmount($amount);

        return DB::transaction(function () use (
            $company,
            $actor,
            $cashAccountId,
            $contraAccountId,
            $normalizedAmount,
            $date,
            $reference,
            $notes,
            $tagIds,
        ): Journal {
            $cashAccount = Account::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->where('is_cash_bank', true)
                ->whereKey($cashAccountId)
                ->lockForUpdate()
                ->first();

            if (! $cashAccount instanceof Account) {
                throw new InvalidArgumentException('Akun sumber dana harus merupakan akun Kas & Bank milik perusahaan ini.');
            }

            $contraAccount = Account::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->whereKey($contraAccountId)
                ->first();

            if (! $contraAccount instanceof Account) {
                throw new InvalidArgumentException('Akun tujuan tidak valid atau tidak dimiliki perusahaan ini.');
            }

            $desc = "Kirim Uang dari {$cashAccount->name} ({$contraAccount->name})";
            if (filled($reference)) {
                $desc .= ' [Ref: '.trim((string) $reference).']';
            }
            if (filled($notes)) {
                $desc .= ' — '.trim((string) $notes);
            }

            return $this->journalPostingService->createAndPostJournal(
                company: $company,
                journalDate: $date->toDateString(),
                description: $desc,
                items: [
                    [
                        'account_id' => (int) $contraAccount->getKey(),
                        'debit' => $normalizedAmount,
                        'credit' => '0.0000',
                        'memo' => $notes ?? 'Pengeluaran: '.$contraAccount->name,
                    ],
                    [
                        'account_id' => (int) $cashAccount->getKey(),
                        'debit' => '0.0000',
                        'credit' => $normalizedAmount,
                        'memo' => 'Keluar dari '.$cashAccount->name,
                    ],
                ],
                branch: $this->resolveMainBranch($company),
                createdBy: $actor,
                tagIds: $tagIds,
            );
        });
    }

    /**
     * Build chronological mutation ledger with exact bcmath opening, running, and closing balances for one Cash & Bank account.
     *
     * @return array{
     *     account_id: int,
     *     account_code: string,
     *     account_name: string,
     *     start_date: string,
     *     end_date: string,
     *     opening_balance: string,
     *     formatted_opening_balance: string,
     *     closing_balance: string,
     *     formatted_closing_balance: string,
     *     total_in: string,
     *     formatted_total_in: string,
     *     total_out: string,
     *     formatted_total_out: string,
     *     mutations: list<array{
     *         journal_id: int,
     *         journal_number: string,
     *         journal_date: string,
     *         description: string,
     *         tags: list<string>,
     *         debit: string,
     *         credit: string,
     *         formatted_debit: string,
     *         formatted_credit: string,
     *         running_balance: string,
     *         formatted_running_balance: string
     *     }>
     * }
     */
    public function getAccountMutations(
        Company $company,
        int $accountId,
        CarbonInterface $startDate,
        CarbonInterface $endDate,
    ): array {
        $companyId = (int) $company->getKey();
        $account = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('is_cash_bank', true)
            ->find($accountId);

        if (! $account instanceof Account) {
            throw new InvalidArgumentException('Akun Kas & Bank tidak ditemukan untuk perusahaan ini.');
        }

        $start = $startDate->toDateString();
        $end = $endDate->toDateString();

        /** Compute opening balance strictly before startDate using bcmath. */
        $openingItems = JournalItem::query()
            ->withoutGlobalScope('company')
            ->select(['acc_journal_items.debit', 'acc_journal_items.credit'])
            ->join('acc_journals', 'acc_journals.id', '=', 'acc_journal_items.journal_id')
            ->where('acc_journals.company_id', $companyId)
            ->where('acc_journals.status', JournalStatus::Posted->value)
            ->where('acc_journal_items.account_id', $accountId)
            ->whereDate('acc_journals.journal_date', '<', $start)
            ->get();

        $openingBalance = '0.0000';
        foreach ($openingItems as $item) {
            $openingBalance = bcadd(
                $openingBalance,
                bcsub((string) $item->debit, (string) $item->credit, self::MONEY_SCALE),
                self::MONEY_SCALE,
            );
        }

        /** Fetch chronological mutations within [startDate, endDate] eager-loading journal & tags. */
        $periodItems = JournalItem::query()
            ->withoutGlobalScope('company')
            ->select('acc_journal_items.*')
            ->join('acc_journals', 'acc_journals.id', '=', 'acc_journal_items.journal_id')
            ->where('acc_journals.company_id', $companyId)
            ->where('acc_journals.status', JournalStatus::Posted->value)
            ->where('acc_journal_items.account_id', $accountId)
            ->whereDate('acc_journals.journal_date', '>=', $start)
            ->whereDate('acc_journals.journal_date', '<=', $end)
            ->orderBy('acc_journals.journal_date')
            ->orderBy('acc_journals.id')
            ->orderBy('acc_journal_items.id')
            ->with([
                'journal' => static fn ($q) => $q->withoutGlobalScope('company')
                    ->with(['tags' => static fn ($tq) => $tq->withoutGlobalScope('company')]),
            ])
            ->get();

        $running = $openingBalance;
        $totalIn = '0.0000';
        $totalOut = '0.0000';
        $mutations = [];

        foreach ($periodItems as $item) {
            $journal = $item->journal;
            if (! $journal instanceof Journal) {
                continue;
            }

            $debit = bcadd((string) $item->debit, '0', self::MONEY_SCALE);
            $credit = bcadd((string) $item->credit, '0', self::MONEY_SCALE);
            $running = bcadd($running, bcsub($debit, $credit, self::MONEY_SCALE), self::MONEY_SCALE);
            $totalIn = bcadd($totalIn, $debit, self::MONEY_SCALE);
            $totalOut = bcadd($totalOut, $credit, self::MONEY_SCALE);

            $mutations[] = [
                'journal_id' => (int) $journal->getKey(),
                'journal_number' => $journal->journal_number,
                'journal_date' => $journal->journal_date->format('d M Y'),
                'description' => $journal->description,
                'tags' => $journal->tags->pluck('name')->values()->all(),
                'debit' => $debit,
                'credit' => $credit,
                'formatted_debit' => bccomp($debit, '0.0000', self::MONEY_SCALE) > 0 ? $this->formatRupiah($debit) : '-',
                'formatted_credit' => bccomp($credit, '0.0000', self::MONEY_SCALE) > 0 ? $this->formatRupiah($credit) : '-',
                'running_balance' => $running,
                'formatted_running_balance' => $this->formatRupiah($running),
            ];
        }

        return [
            'account_id' => (int) $account->getKey(),
            'account_code' => $account->code,
            'account_name' => $account->name,
            'start_date' => $start,
            'end_date' => $end,
            'opening_balance' => $openingBalance,
            'formatted_opening_balance' => $this->formatRupiah($openingBalance),
            'closing_balance' => $running,
            'formatted_closing_balance' => $this->formatRupiah($running),
            'total_in' => $totalIn,
            'formatted_total_in' => $this->formatRupiah($totalIn),
            'total_out' => $totalOut,
            'formatted_total_out' => $this->formatRupiah($totalOut),
            'mutations' => $mutations,
        ];
    }

    /**
     * Build a monthly Cash In vs Cash Out chart dataset over the last N months from posted Cash & Bank account entries.
     *
     * @return array{labels: list<string>, cash_in: list<float>, cash_out: list<float>}
     */
    public function getMonthlyCashflowSeries(Company $company, int $months = 6): array
    {
        $companyId = (int) $company->getKey();
        $cashAccountIds = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('is_cash_bank', true)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $anchor = CarbonImmutable::now()->startOfMonth();
        $monthKeys = [];
        $labels = [];
        $inBuckets = [];
        $outBuckets = [];

        for ($i = $months - 1; $i >= 0; $i--) {
            $month = $anchor->subMonths($i);
            $key = $month->format('Y-m');
            $monthKeys[] = $key;
            $labels[] = $month->translatedFormat('M Y');
            $inBuckets[$key] = '0.0000';
            $outBuckets[$key] = '0.0000';
        }

        if ($cashAccountIds !== []) {
            $rangeStart = $anchor->subMonths($months - 1)->toDateString();
            $rangeEnd = $anchor->endOfMonth()->toDateString();

            $items = JournalItem::query()
                ->withoutGlobalScope('company')
                ->select([
                    'acc_journals.journal_date',
                    'acc_journal_items.debit',
                    'acc_journal_items.credit',
                ])
                ->join('acc_journals', 'acc_journals.id', '=', 'acc_journal_items.journal_id')
                ->where('acc_journals.company_id', $companyId)
                ->where('acc_journals.status', JournalStatus::Posted->value)
                ->whereIn('acc_journal_items.account_id', $cashAccountIds)
                ->whereDate('acc_journals.journal_date', '>=', $rangeStart)
                ->whereDate('acc_journals.journal_date', '<=', $rangeEnd)
                ->get();

            foreach ($items as $item) {
                $monthKey = substr((string) $item->journal_date, 0, 7);
                if (! isset($inBuckets[$monthKey])) {
                    continue;
                }

                $inBuckets[$monthKey] = bcadd($inBuckets[$monthKey], (string) $item->debit, self::MONEY_SCALE);
                $outBuckets[$monthKey] = bcadd($outBuckets[$monthKey], (string) $item->credit, self::MONEY_SCALE);
            }
        }

        $cashInSeries = [];
        $cashOutSeries = [];
        foreach ($monthKeys as $key) {
            $cashInSeries[] = (float) bcadd($inBuckets[$key], '0', 2);
            $cashOutSeries[] = (float) bcadd($outBuckets[$key], '0', 2);
        }

        return [
            'labels' => $labels,
            'cash_in' => $cashInSeries,
            'cash_out' => $cashOutSeries,
        ];
    }

    /**
     * Validate numeric decimal syntax and enforce strictly positive monetary amount at scale 4.
     */
    private function normalizePositiveAmount(string $value): string
    {
        $trimmed = trim($value);

        if (! preg_match('/^-?\d+(\.\d+)?$/', $trimmed)) {
            throw new InvalidArgumentException('Format nominal uang tidak valid.');
        }

        $normalized = bcadd($trimmed, '0', self::MONEY_SCALE);

        if (bccomp($normalized, '0.0000', self::MONEY_SCALE) <= 0) {
            throw new InvalidArgumentException('Nominal transaksi harus lebih besar dari nol.');
        }

        return $normalized;
    }

    /**
     * Resolve the main branch of the given company for journal attribution.
     */
    private function resolveMainBranch(Company $company): ?Branch
    {
        return Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->orderByDesc('is_main')
            ->orderBy('id')
            ->first();
    }

    /**
     * Format a bcmath decimal string into Indonesian Rupiah display format.
     */
    private function formatRupiah(string $amount): string
    {
        $isNegative = str_starts_with($amount, '-');
        $absolute = $isNegative ? substr($amount, 1) : $amount;
        $formatted = 'Rp '.number_format((float) $absolute, 2, ',', '.');

        return $isNegative ? '-'.$formatted : $formatted;
    }
}

