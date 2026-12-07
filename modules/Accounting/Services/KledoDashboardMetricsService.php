<?php

declare(strict_types=1);

namespace Modules\Accounting\Services;

use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Enums\ExpenseStatus;
use Modules\Accounting\Enums\JournalStatus;
use Modules\Accounting\Enums\NormalBalance;
use Modules\Accounting\Filament\Pages\CashBankPage;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Expense;
use Modules\Accounting\Models\Journal;
use Modules\Accounting\Models\JournalItem;
use Modules\Core\Filament\Resources\InventoryStockResource;
use Modules\Core\Filament\Resources\StockAdjustmentResource;
use Modules\Core\Models\Branch;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\Tag;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Enums\PosShiftStatus;
use Modules\Transaction\Enums\PurchaseBillStatus;
use Modules\Transaction\Enums\PurchaseOrderStatus;
use Modules\Transaction\Filament\Resources\OrderResource;
use Modules\Transaction\Filament\Resources\PurchaseBillResource;
use Modules\Transaction\Filament\Resources\PurchaseOrderResource;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Models\PosShift;
use Modules\Transaction\Models\PurchaseBill;
use Modules\Transaction\Models\PurchaseOrder;
use Modules\Transaction\Models\PurchasePayment;

/**
 * Centralized bcmath-backed metrics engine powering the Kledo-style /app Dashboard, interactive filters, and PDF summary.
 */
class KledoDashboardMetricsService
{
    public const PRESET_THIS_MONTH = 'this_month';

    public const PRESET_LAST_MONTH = 'last_month';

    public const PRESET_LAST_3_MONTHS = 'last_3_months';

    public const PRESET_LAST_6_MONTHS = 'last_6_months';

    public const PRESET_THIS_YEAR = 'this_year';

    public const PRESET_CUSTOM = 'custom';

    private const MONEY_SCALE = 4;

    /**
     * Standard Kledo-style watchlist account codes prioritized in the Watchlist Accounts table.
     *
     * @var list<string>
     */
    private const WATCHLIST_CODES = [
        '1101',
        '1102',
        '1104',
        '1201',
        '2101',
        '4101',
        '5101',
        '6102',
    ];

    /**
     * Clean, high-contrast chart palette suitable for both Light Mode and Zinc Dark Mode.
     *
     * @var list<string>
     */
    private const DONUT_PALETTE = [
        '#2563eb',
        '#10b981',
        '#f59e0b',
        '#8b5cf6',
        '#06b6d4',
        '#f43f5e',
        '#64748b',
    ];

    /**
     * Return human-readable Indonesian labels for all dashboard period presets.
     *
     * @return array<string, string>
     */
    public static function periodPresetOptions(): array
    {
        return [
            self::PRESET_THIS_MONTH => 'Bulan Ini',
            self::PRESET_LAST_MONTH => 'Bulan Lalu',
            self::PRESET_LAST_3_MONTHS => '3 Bulan Terakhir',
            self::PRESET_LAST_6_MONTHS => '6 Bulan Terakhir',
            self::PRESET_THIS_YEAR => 'Tahun Ini (YTD)',
            self::PRESET_CUSTOM => 'Rentang Kustom',
        ];
    }

    /**
     * Resolve and strictly tenant-validate dashboard filter parameters into normalized date windows and metadata.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     period_preset: string,
     *     start_date: CarbonImmutable,
     *     end_date: CarbonImmutable,
     *     prev_start_date: CarbonImmutable,
     *     prev_end_date: CarbonImmutable,
     *     period_label: string,
     *     tag_id: int|null,
     *     tag_name: string|null,
     *     branch_id: int|null,
     *     branch_name: string|null,
     *     filter_summary: string
     * }
     */
    public function resolveFilters(Company $company, array $filters = []): array
    {
        $companyId = (int) $company->getKey();
        $now = CarbonImmutable::now();

        $rawPreset = is_string($filters['period_preset'] ?? null)
            ? trim($filters['period_preset'])
            : self::PRESET_THIS_MONTH;

        $preset = array_key_exists($rawPreset, self::periodPresetOptions())
            ? $rawPreset
            : self::PRESET_THIS_MONTH;

        [$startDate, $endDate] = $this->resolveDateRange($preset, $filters, $now);
        [$prevStartDate, $prevEndDate] = $this->resolvePreviousRange($preset, $startDate, $endDate);

        $tagId = null;
        $tagName = null;
        $rawTagId = $filters['tag_id'] ?? null;
        if (is_numeric($rawTagId) && (int) $rawTagId > 0) {
            $tag = Tag::query()
                ->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereKey((int) $rawTagId)
                ->first(['id', 'name']);

            if ($tag instanceof Tag) {
                $tagId = (int) $tag->getKey();
                $tagName = $tag->name;
            }
        }

        $branchId = null;
        $branchName = null;
        $rawBranchId = $filters['branch_id'] ?? null;
        if (is_numeric($rawBranchId) && (int) $rawBranchId > 0) {
            $branch = Branch::query()
                ->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereKey((int) $rawBranchId)
                ->first(['id', 'name']);

            if ($branch instanceof Branch) {
                $branchId = (int) $branch->getKey();
                $branchName = $branch->name;
            }
        }

        $periodLabel = $startDate->format('d M Y').' s/d '.$endDate->format('d M Y');
        $summaryParts = [self::periodPresetOptions()[$preset].' ('.$periodLabel.')'];
        $summaryParts[] = 'Divisi: '.($tagName ?? 'Semua Divisi');
        $summaryParts[] = 'Cabang: '.($branchName ?? 'Semua Cabang');

        return [
            'period_preset' => $preset,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'prev_start_date' => $prevStartDate,
            'prev_end_date' => $prevEndDate,
            'period_label' => $periodLabel,
            'tag_id' => $tagId,
            'tag_name' => $tagName,
            'branch_id' => $branchId,
            'branch_name' => $branchName,
            'filter_summary' => implode(' • ', $summaryParts),
        ];
    }

    /**
     * Compute the 4 top executive KPI summary cards strictly via bcmath with period-over-period trends.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     filters: array<string, mixed>,
     *     has_accounting: bool,
     *     cash_bank: array{amount: string, formatted: string, is_negative: bool, description: string},
     *     sales: array{amount: string, formatted: string, previous_amount: string, delta_percent: string|null, delta_label: string, trend: string},
     *     expenses: array{amount: string, formatted: string, previous_amount: string, delta_percent: string|null, delta_label: string, trend: string},
     *     net_profit: array{amount: string, formatted: string, previous_amount: string, delta_percent: string|null, delta_label: string, is_positive: bool, margin_label: string}
     * }
     */
    public function getExecutiveKpiSummary(Company $company, array $filters = []): array
    {
        $resolved = $this->resolveFilters($company, $filters);
        $companyId = (int) $company->getKey();
        $hasAccounting = $company->hasActiveModule('accounting');

        /** 1. Total Cash & Bank (posted accounting ledger when accounting is active; settled cash estimate on Starter). */
        if ($hasAccounting) {
            $cashSummary = $this->computeAccountingCashBankBalance(
                $companyId,
                $resolved['end_date'],
                $resolved['tag_id'],
                $resolved['branch_id'],
            );
            $cashAmount = $cashSummary['total'];
            $accountCount = $cashSummary['account_count'];
            $cashDescription = $accountCount > 0
                ? "{$accountCount} rekening Kas & Bank aktif"
                : 'Belum ada rekening Kas & Bank';
        } else {
            $cashAmount = $this->computeStarterEstimatedCash(
                $companyId,
                $resolved['end_date'],
                $resolved['tag_id'],
                $resolved['branch_id'],
            );
            $cashDescription = 'Estimasi arus kas bersih transaksi lunas';
        }

        /** 2. Total Sales (current period & previous comparison period). */
        $salesCurrent = $this->sumNetSales($companyId, $resolved['start_date'], $resolved['end_date'], $resolved['tag_id'], $resolved['branch_id']);
        $salesPrevious = $this->sumNetSales($companyId, $resolved['prev_start_date'], $resolved['prev_end_date'], $resolved['tag_id'], $resolved['branch_id']);
        $salesTrend = $this->computeTrendMeta($salesCurrent, $salesPrevious, higherIsBetter: true);

        /** 3. Total Expenses & Purchases (current period & previous comparison period). */
        $expensesCurrent = $this->sumTotalCosts($companyId, $resolved['start_date'], $resolved['end_date'], $resolved['tag_id'], $resolved['branch_id']);
        $expensesPrevious = $this->sumTotalCosts($companyId, $resolved['prev_start_date'], $resolved['prev_end_date'], $resolved['tag_id'], $resolved['branch_id']);
        $expensesTrend = $this->computeTrendMeta($expensesCurrent, $expensesPrevious, higherIsBetter: false);

        /** 4. Estimated Net Profit = Sales - Costs. */
        $profitCurrent = bcsub($salesCurrent, $expensesCurrent, self::MONEY_SCALE);
        $profitPrevious = bcsub($salesPrevious, $expensesPrevious, self::MONEY_SCALE);
        $profitTrend = $this->computeTrendMeta($profitCurrent, $profitPrevious, higherIsBetter: true);
        $isProfitPositive = bccomp($profitCurrent, '0.0000', self::MONEY_SCALE) >= 0;

        $marginLabel = 'Margin 0%';
        if (bccomp($salesCurrent, '0.0000', self::MONEY_SCALE) > 0) {
            $marginRatio = bcmul(bcdiv($profitCurrent, $salesCurrent, 6), '100', 1);
            $marginLabel = 'Margin '.$marginRatio.'%';
        }

        return [
            'filters' => $resolved,
            'has_accounting' => $hasAccounting,
            'cash_bank' => [
                'amount' => $cashAmount,
                'formatted' => $this->formatRupiah($cashAmount),
                'is_negative' => bccomp($cashAmount, '0.0000', self::MONEY_SCALE) < 0,
                'description' => $cashDescription,
            ],
            'sales' => [
                'amount' => $salesCurrent,
                'formatted' => $this->formatRupiah($salesCurrent),
                'previous_amount' => $salesPrevious,
                'delta_percent' => $salesTrend['percent'],
                'delta_label' => $salesTrend['label'],
                'trend' => $salesTrend['direction'],
            ],
            'expenses' => [
                'amount' => $expensesCurrent,
                'formatted' => $this->formatRupiah($expensesCurrent),
                'previous_amount' => $expensesPrevious,
                'delta_percent' => $expensesTrend['percent'],
                'delta_label' => $expensesTrend['label'],
                'trend' => $expensesTrend['direction'],
            ],
            'net_profit' => [
                'amount' => $profitCurrent,
                'formatted' => $this->formatRupiah($profitCurrent),
                'previous_amount' => $profitPrevious,
                'delta_percent' => $profitTrend['percent'],
                'delta_label' => $profitTrend['label'],
                'is_positive' => $isProfitPositive,
                'margin_label' => $marginLabel,
            ],
        ];
    }

    /**
     * Build the signature Kledo "Tagihan yang Perlu Diterima" (AR) and "Tagihan yang Perlu Dibayar" (AP) card metrics.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     receivable: array{
     *         total: string,
     *         formatted_total: string,
     *         open_count: int,
     *         unmatured_total: string,
     *         formatted_unmatured: string,
     *         unmatured_count: int,
     *         overdue_total: string,
     *         formatted_overdue: string,
     *         overdue_count: int,
     *         paid_in_period_total: string,
     *         formatted_paid_in_period: string,
     *         paid_in_period_count: int,
     *         collection_rate: string,
     *         collection_width_style: string,
     *         url: string
     *     },
     *     payable: array{
     *         total: string,
     *         formatted_total: string,
     *         open_count: int,
     *         unmatured_total: string,
     *         formatted_unmatured: string,
     *         unmatured_count: int,
     *         overdue_total: string,
     *         formatted_overdue: string,
     *         overdue_count: int,
     *         paid_in_period_total: string,
     *         formatted_paid_in_period: string,
     *         paid_in_period_count: int,
     *         payment_rate: string,
     *         payment_width_style: string,
     *         url: string
     *     }
     * }
     */
    public function getReceivablePayableCards(Company $company, array $filters = []): array
    {
        $resolved = $this->resolveFilters($company, $filters);
        $companyId = (int) $company->getKey();
        $today = Carbon::now()->startOfDay();
        $startStr = $resolved['start_date']->toDateString();
        $endStr = $resolved['end_date']->toDateString();

        /** Aggregate open Accounts Receivable (Sales Orders). */
        $openOrders = Order::query()
            ->withoutGlobalScopes()
            ->with([
                'payments' => static fn ($q) => $q->withoutGlobalScopes()
                    ->where('status', PaymentTransactionStatus::Paid->value),
            ])
            ->where('company_id', $companyId)
            ->where('order_status', '!=', OrderStatus::Cancelled->value)
            ->whereIn('payment_status', [PaymentStatus::Unpaid->value, PaymentStatus::Partial->value])
            ->when($resolved['branch_id'] !== null, static fn (Builder $q) => $q->where('branch_id', $resolved['branch_id']))
            ->when($resolved['tag_id'] !== null, static fn (Builder $q) => $q->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $resolved['tag_id'])))
            ->get();

        $arTotal = '0.0000';
        $arUnmatured = '0.0000';
        $arOverdue = '0.0000';
        $arOpenCount = 0;
        $arUnmaturedCount = 0;
        $arOverdueCount = 0;

        foreach ($openOrders as $order) {
            $paid = '0.0000';
            foreach ($order->payments as $payment) {
                $paid = bcadd($paid, (string) $payment->amount, self::MONEY_SCALE);
            }

            $settled = bcadd($paid, (string) ($order->returned_credit_amount ?? '0.0000'), self::MONEY_SCALE);
            $remaining = bcsub((string) $order->grand_total, $settled, self::MONEY_SCALE);
            if (bccomp($remaining, '0.0000', self::MONEY_SCALE) <= 0) {
                continue;
            }

            $arTotal = bcadd($arTotal, $remaining, self::MONEY_SCALE);
            $arOpenCount++;

            if ($order->due_date !== null && $order->due_date->copy()->startOfDay()->lt($today)) {
                $arOverdue = bcadd($arOverdue, $remaining, self::MONEY_SCALE);
                $arOverdueCount++;
            } else {
                $arUnmatured = bcadd($arUnmatured, $remaining, self::MONEY_SCALE);
                $arUnmaturedCount++;
            }
        }

        /** Aggregate Sales payments received during the filtered period. */
        $arPayments = Payment::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', PaymentTransactionStatus::Paid->value)
            ->where(static function (Builder $q) use ($startStr, $endStr): void {
                $q->where(static function (Builder $inner) use ($startStr, $endStr): void {
                    $inner->whereNotNull('paid_at')
                        ->whereDate('paid_at', '>=', $startStr)
                        ->whereDate('paid_at', '<=', $endStr);
                })->orWhere(static function (Builder $inner) use ($startStr, $endStr): void {
                    $inner->whereNull('paid_at')
                        ->whereDate('created_at', '>=', $startStr)
                        ->whereDate('created_at', '<=', $endStr);
                });
            })
            ->whereHas('order', static function (Builder $q) use ($companyId, $resolved): void {
                $q->withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->where('order_status', '!=', OrderStatus::Cancelled->value)
                    ->when($resolved['branch_id'] !== null, static fn (Builder $bq) => $bq->where('branch_id', $resolved['branch_id']))
                    ->when($resolved['tag_id'] !== null, static fn (Builder $bq) => $bq->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $resolved['tag_id'])));
            })
            ->get(['amount']);

        $arPaidPeriod = '0.0000';
        foreach ($arPayments as $payment) {
            $arPaidPeriod = bcadd($arPaidPeriod, (string) $payment->amount, self::MONEY_SCALE);
        }

        $arRate = $this->computeRatePercentage($arPaidPeriod, bcadd($arPaidPeriod, $arTotal, self::MONEY_SCALE));

        /** Aggregate open Accounts Payable (Supplier Purchase Bills). */
        $openBills = PurchaseBill::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('status', [PurchaseBillStatus::Unpaid->value, PurchaseBillStatus::Partial->value])
            ->when($resolved['branch_id'] !== null, static fn (Builder $q) => $q->where('branch_id', $resolved['branch_id']))
            ->when($resolved['tag_id'] !== null, static fn (Builder $q) => $q->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $resolved['tag_id'])))
            ->get();

        $apTotal = '0.0000';
        $apUnmatured = '0.0000';
        $apOverdue = '0.0000';
        $apOpenCount = 0;
        $apUnmaturedCount = 0;
        $apOverdueCount = 0;

        foreach ($openBills as $bill) {
            $remaining = $bill->remainingAmount();
            if (bccomp($remaining, '0.0000', self::MONEY_SCALE) <= 0) {
                continue;
            }

            $apTotal = bcadd($apTotal, $remaining, self::MONEY_SCALE);
            $apOpenCount++;

            if ($bill->due_date !== null && $bill->due_date->copy()->startOfDay()->lt($today)) {
                $apOverdue = bcadd($apOverdue, $remaining, self::MONEY_SCALE);
                $apOverdueCount++;
            } else {
                $apUnmatured = bcadd($apUnmatured, $remaining, self::MONEY_SCALE);
                $apUnmaturedCount++;
            }
        }

        /** Aggregate AP payments made during the filtered period. */
        $apPayments = PurchasePayment::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereDate('payment_date', '>=', $startStr)
            ->whereDate('payment_date', '<=', $endStr)
            ->whereHas('purchaseBill', static function (Builder $q) use ($companyId, $resolved): void {
                $q->withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->where('status', '!=', PurchaseBillStatus::Cancelled->value)
                    ->when($resolved['branch_id'] !== null, static fn (Builder $bq) => $bq->where('branch_id', $resolved['branch_id']))
                    ->when($resolved['tag_id'] !== null, static fn (Builder $bq) => $bq->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $resolved['tag_id'])));
            })
            ->get(['amount']);

        $apPaidPeriod = '0.0000';
        foreach ($apPayments as $payment) {
            $apPaidPeriod = bcadd($apPaidPeriod, (string) $payment->amount, self::MONEY_SCALE);
        }

        $apRate = $this->computeRatePercentage($apPaidPeriod, bcadd($apPaidPeriod, $apTotal, self::MONEY_SCALE));

        return [
            'receivable' => [
                'total' => $arTotal,
                'formatted_total' => $this->formatRupiah($arTotal),
                'open_count' => $arOpenCount,
                'unmatured_total' => $arUnmatured,
                'formatted_unmatured' => $this->formatRupiah($arUnmatured),
                'unmatured_count' => $arUnmaturedCount,
                'overdue_total' => $arOverdue,
                'formatted_overdue' => $this->formatRupiah($arOverdue),
                'overdue_count' => $arOverdueCount,
                'paid_in_period_total' => $arPaidPeriod,
                'formatted_paid_in_period' => $this->formatRupiah($arPaidPeriod),
                'paid_in_period_count' => $arPayments->count(),
                'collection_rate' => $arRate,
                'collection_width_style' => 'width: '.$arRate.'%',
                'url' => OrderResource::getUrl('index', ['tenant' => $company], panel: 'app'),
            ],
            'payable' => [
                'total' => $apTotal,
                'formatted_total' => $this->formatRupiah($apTotal),
                'open_count' => $apOpenCount,
                'unmatured_total' => $apUnmatured,
                'formatted_unmatured' => $this->formatRupiah($apUnmatured),
                'unmatured_count' => $apUnmaturedCount,
                'overdue_total' => $apOverdue,
                'formatted_overdue' => $this->formatRupiah($apOverdue),
                'overdue_count' => $apOverdueCount,
                'paid_in_period_total' => $apPaidPeriod,
                'formatted_paid_in_period' => $this->formatRupiah($apPaidPeriod),
                'paid_in_period_count' => $apPayments->count(),
                'payment_rate' => $apRate,
                'payment_width_style' => 'width: '.$apRate.'%',
                'url' => PurchaseBillResource::getUrl('index', ['tenant' => $company], panel: 'app'),
            ],
        ];
    }

    /**
     * Build Cash Flow chart dataset (Cash In vs Cash Out) across monthly or daily buckets respecting active filters.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     labels: list<string>,
     *     cash_in: list<float>,
     *     cash_out: list<float>,
     *     total_in: string,
     *     formatted_total_in: string,
     *     total_out: string,
     *     formatted_total_out: string,
     *     net_cash_flow: string,
     *     formatted_net_cash_flow: string,
     *     is_net_positive: bool,
     *     period_description: string
     * }
     */
    public function getCashFlowChartData(Company $company, array $filters = []): array
    {
        $resolved = $this->resolveFilters($company, $filters);
        $companyId = (int) $company->getKey();
        $hasAccounting = $company->hasActiveModule('accounting');

        $buckets = $this->buildTimeBuckets($resolved);
        $rangeStart = $buckets['range_start'];
        $rangeEnd = $buckets['range_end'];
        $isDaily = $buckets['is_daily'];

        $inMap = array_fill_keys($buckets['keys'], '0.0000');
        $outMap = array_fill_keys($buckets['keys'], '0.0000');

        if ($hasAccounting) {
            $cashAccountIds = Account::query()
                ->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('is_cash_bank', true)
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            if ($cashAccountIds !== []) {
                $journalQuery = JournalItem::query()
                    ->withoutGlobalScopes()
                    ->select([
                        'acc_journals.journal_date',
                        'acc_journal_items.debit',
                        'acc_journal_items.credit',
                    ])
                    ->join('acc_journals', 'acc_journals.id', '=', 'acc_journal_items.journal_id')
                    ->where('acc_journals.company_id', $companyId)
                    ->where('acc_journals.status', JournalStatus::Posted->value)
                    ->whereIn('acc_journal_items.account_id', $cashAccountIds)
                    ->whereDate('acc_journals.journal_date', '>=', $rangeStart->toDateString())
                    ->whereDate('acc_journals.journal_date', '<=', $rangeEnd->toDateString())
                    ->when($resolved['branch_id'] !== null, static fn (Builder $q) => $q->where('acc_journals.branch_id', $resolved['branch_id']));

                if ($resolved['tag_id'] !== null) {
                    $journalQuery->whereExists(static function ($sub) use ($companyId, $resolved): void {
                        $sub->selectRaw('1')
                            ->from('taggables')
                            ->whereColumn('taggables.taggable_id', 'acc_journals.id')
                            ->where('taggables.taggable_type', Journal::class)
                            ->where('taggables.company_id', $companyId)
                            ->where('taggables.tag_id', $resolved['tag_id']);
                    });
                }

                foreach ($journalQuery->get() as $item) {
                    $bucketKey = $isDaily
                        ? substr((string) $item->journal_date, 0, 10)
                        : substr((string) $item->journal_date, 0, 7);

                    if (! isset($inMap[$bucketKey])) {
                        continue;
                    }

                    $inMap[$bucketKey] = bcadd($inMap[$bucketKey], (string) $item->debit, self::MONEY_SCALE);
                    $outMap[$bucketKey] = bcadd($outMap[$bucketKey], (string) $item->credit, self::MONEY_SCALE);
                }
            }
        } else {
            /** Starter fallback: compute cash inflows from paid Order payments and outflows from AP payments + paid expenses. */
            $payments = Payment::query()
                ->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('status', PaymentTransactionStatus::Paid->value)
                ->where(static function (Builder $q) use ($rangeStart, $rangeEnd): void {
                    $s = $rangeStart->toDateString();
                    $e = $rangeEnd->toDateString();
                    $q->where(static fn (Builder $i) => $i->whereNotNull('paid_at')->whereDate('paid_at', '>=', $s)->whereDate('paid_at', '<=', $e))
                        ->orWhere(static fn (Builder $i) => $i->whereNull('paid_at')->whereDate('created_at', '>=', $s)->whereDate('created_at', '<=', $e));
                })
                ->whereHas('order', static function (Builder $q) use ($companyId, $resolved): void {
                    $q->withoutGlobalScopes()
                        ->where('company_id', $companyId)
                        ->where('order_status', '!=', OrderStatus::Cancelled->value)
                        ->when($resolved['branch_id'] !== null, static fn (Builder $bq) => $bq->where('branch_id', $resolved['branch_id']))
                        ->when($resolved['tag_id'] !== null, static fn (Builder $bq) => $bq->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $resolved['tag_id'])));
                })
                ->get(['amount', 'paid_at', 'created_at']);

            foreach ($payments as $payment) {
                $dateStr = ($payment->paid_at ?? $payment->created_at)?->toDateString() ?? '';
                $bucketKey = $isDaily ? substr($dateStr, 0, 10) : substr($dateStr, 0, 7);
                if (isset($inMap[$bucketKey])) {
                    $inMap[$bucketKey] = bcadd($inMap[$bucketKey], (string) $payment->amount, self::MONEY_SCALE);
                }
            }

            $apPayments = PurchasePayment::query()
                ->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereDate('payment_date', '>=', $rangeStart->toDateString())
                ->whereDate('payment_date', '<=', $rangeEnd->toDateString())
                ->whereHas('purchaseBill', static function (Builder $q) use ($companyId, $resolved): void {
                    $q->withoutGlobalScopes()
                        ->where('company_id', $companyId)
                        ->when($resolved['branch_id'] !== null, static fn (Builder $bq) => $bq->where('branch_id', $resolved['branch_id']))
                        ->when($resolved['tag_id'] !== null, static fn (Builder $bq) => $bq->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $resolved['tag_id'])));
                })
                ->get(['amount', 'payment_date']);

            foreach ($apPayments as $payment) {
                $dateStr = $payment->payment_date->toDateString();
                $bucketKey = $isDaily ? substr($dateStr, 0, 10) : substr($dateStr, 0, 7);
                if (isset($outMap[$bucketKey])) {
                    $outMap[$bucketKey] = bcadd($outMap[$bucketKey], (string) $payment->amount, self::MONEY_SCALE);
                }
            }

            $paidExpenses = Expense::query()
                ->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('status', ExpenseStatus::Paid->value)
                ->whereDate('expense_date', '>=', $rangeStart->toDateString())
                ->whereDate('expense_date', '<=', $rangeEnd->toDateString())
                ->when($resolved['branch_id'] !== null, static fn (Builder $q) => $q->where('branch_id', $resolved['branch_id']))
                ->when($resolved['tag_id'] !== null, static fn (Builder $q) => $q->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $resolved['tag_id'])))
                ->get(['amount', 'expense_date']);

            foreach ($paidExpenses as $expense) {
                $dateStr = $expense->expense_date->toDateString();
                $bucketKey = $isDaily ? substr($dateStr, 0, 10) : substr($dateStr, 0, 7);
                if (isset($outMap[$bucketKey])) {
                    $outMap[$bucketKey] = bcadd($outMap[$bucketKey], (string) $expense->amount, self::MONEY_SCALE);
                }
            }
        }

        $totalIn = '0.0000';
        $totalOut = '0.0000';
        $cashInSeries = [];
        $cashOutSeries = [];

        foreach ($buckets['keys'] as $key) {
            $totalIn = bcadd($totalIn, $inMap[$key], self::MONEY_SCALE);
            $totalOut = bcadd($totalOut, $outMap[$key], self::MONEY_SCALE);

            /** Convert to numeric only at the final Chart.js rendering boundary. */
            $cashInSeries[] = (float) bcadd($inMap[$key], '0', 2);
            $cashOutSeries[] = (float) bcadd($outMap[$key], '0', 2);
        }

        $netCashFlow = bcsub($totalIn, $totalOut, self::MONEY_SCALE);

        return [
            'labels' => $buckets['labels'],
            'cash_in' => $cashInSeries,
            'cash_out' => $cashOutSeries,
            'total_in' => $totalIn,
            'formatted_total_in' => $this->formatRupiah($totalIn),
            'total_out' => $totalOut,
            'formatted_total_out' => $this->formatRupiah($totalOut),
            'net_cash_flow' => $netCashFlow,
            'formatted_net_cash_flow' => $this->formatRupiah($netCashFlow),
            'is_net_positive' => bccomp($netCashFlow, '0.0000', self::MONEY_SCALE) >= 0,
            'period_description' => $buckets['description'],
        ];
    }

    /**
     * Build Profit & Loss trend chart dataset (Sales vs Expenses & Purchases) respecting Tag/Division and Branch filters.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     labels: list<string>,
     *     sales: list<float>,
     *     expenses: list<float>,
     *     total_sales: string,
     *     formatted_total_sales: string,
     *     total_expenses: string,
     *     formatted_total_expenses: string,
     *     net_profit: string,
     *     formatted_net_profit: string,
     *     is_profit_positive: bool,
     *     period_description: string
     * }
     */
    public function getProfitLossChartData(Company $company, array $filters = []): array
    {
        $resolved = $this->resolveFilters($company, $filters);
        $companyId = (int) $company->getKey();
        $buckets = $this->buildTimeBuckets($resolved);
        $rangeStart = $buckets['range_start'];
        $rangeEnd = $buckets['range_end'];
        $isDaily = $buckets['is_daily'];

        $salesMap = array_fill_keys($buckets['keys'], '0.0000');
        $costsMap = array_fill_keys($buckets['keys'], '0.0000');

        $orders = Order::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('order_status', '!=', OrderStatus::Cancelled->value)
            ->whereDate('created_at', '>=', $rangeStart->toDateString())
            ->whereDate('created_at', '<=', $rangeEnd->toDateString())
            ->when($resolved['branch_id'] !== null, static fn (Builder $q) => $q->where('branch_id', $resolved['branch_id']))
            ->when($resolved['tag_id'] !== null, static fn (Builder $q) => $q->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $resolved['tag_id'])))
            ->get(['grand_total', 'returned_credit_amount', 'created_at']);

        foreach ($orders as $order) {
            $dateStr = $order->created_at?->toDateString() ?? '';
            $bucketKey = $isDaily ? substr($dateStr, 0, 10) : substr($dateStr, 0, 7);
            if (! isset($salesMap[$bucketKey])) {
                continue;
            }

            $netOrder = bcsub((string) $order->grand_total, (string) ($order->returned_credit_amount ?? '0.0000'), self::MONEY_SCALE);
            if (bccomp($netOrder, '0.0000', self::MONEY_SCALE) < 0) {
                $netOrder = '0.0000';
            }

            $salesMap[$bucketKey] = bcadd($salesMap[$bucketKey], $netOrder, self::MONEY_SCALE);
        }

        $expenses = Expense::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereDate('expense_date', '>=', $rangeStart->toDateString())
            ->whereDate('expense_date', '<=', $rangeEnd->toDateString())
            ->when($resolved['branch_id'] !== null, static fn (Builder $q) => $q->where('branch_id', $resolved['branch_id']))
            ->when($resolved['tag_id'] !== null, static fn (Builder $q) => $q->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $resolved['tag_id'])))
            ->get(['amount', 'expense_date']);

        foreach ($expenses as $expense) {
            $dateStr = $expense->expense_date->toDateString();
            $bucketKey = $isDaily ? substr($dateStr, 0, 10) : substr($dateStr, 0, 7);
            if (isset($costsMap[$bucketKey])) {
                $costsMap[$bucketKey] = bcadd($costsMap[$bucketKey], (string) $expense->amount, self::MONEY_SCALE);
            }
        }

        $bills = PurchaseBill::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', '!=', PurchaseBillStatus::Cancelled->value)
            ->whereDate('bill_date', '>=', $rangeStart->toDateString())
            ->whereDate('bill_date', '<=', $rangeEnd->toDateString())
            ->when($resolved['branch_id'] !== null, static fn (Builder $q) => $q->where('branch_id', $resolved['branch_id']))
            ->when($resolved['tag_id'] !== null, static fn (Builder $q) => $q->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $resolved['tag_id'])))
            ->get(['grand_total', 'returned_credit_amount', 'bill_date']);

        foreach ($bills as $bill) {
            $dateStr = $bill->bill_date->toDateString();
            $bucketKey = $isDaily ? substr($dateStr, 0, 10) : substr($dateStr, 0, 7);
            if (! isset($costsMap[$bucketKey])) {
                continue;
            }

            $netBill = bcsub((string) $bill->grand_total, (string) ($bill->returned_credit_amount ?? '0.0000'), self::MONEY_SCALE);
            if (bccomp($netBill, '0.0000', self::MONEY_SCALE) < 0) {
                $netBill = '0.0000';
            }

            $costsMap[$bucketKey] = bcadd($costsMap[$bucketKey], $netBill, self::MONEY_SCALE);
        }

        $totalSales = '0.0000';
        $totalExpenses = '0.0000';
        $salesSeries = [];
        $expenseSeries = [];

        foreach ($buckets['keys'] as $key) {
            $totalSales = bcadd($totalSales, $salesMap[$key], self::MONEY_SCALE);
            $totalExpenses = bcadd($totalExpenses, $costsMap[$key], self::MONEY_SCALE);

            /** Convert to numeric strictly at the final Chart.js dataset boundary. */
            $salesSeries[] = (float) bcadd($salesMap[$key], '0', 2);
            $expenseSeries[] = (float) bcadd($costsMap[$key], '0', 2);
        }

        $netProfit = bcsub($totalSales, $totalExpenses, self::MONEY_SCALE);

        return [
            'labels' => $buckets['labels'],
            'sales' => $salesSeries,
            'expenses' => $expenseSeries,
            'total_sales' => $totalSales,
            'formatted_total_sales' => $this->formatRupiah($totalSales),
            'total_expenses' => $totalExpenses,
            'formatted_total_expenses' => $this->formatRupiah($totalExpenses),
            'net_profit' => $netProfit,
            'formatted_net_profit' => $this->formatRupiah($netProfit),
            'is_profit_positive' => bccomp($netProfit, '0.0000', self::MONEY_SCALE) >= 0,
            'period_description' => $buckets['description'],
        ];
    }

    /**
     * List all tenant Cash & Bank accounts with running balances up to the filtered end date (Accounting module only).
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     enabled: bool,
     *     accounts: list<array{
     *         account_id: int,
     *         code: string,
     *         name: string,
     *         balance: string,
     *         formatted_balance: string,
     *         is_negative: bool,
     *         share_percent: string,
     *         share_width_style: string
     *     }>,
     *     total_balance: string,
     *     formatted_total_balance: string,
     *     is_total_negative: bool,
     *     cash_bank_url: string|null
     * }
     */
    public function getCashBankAccountsBreakdown(Company $company, array $filters = []): array
    {
        if (! $company->hasActiveModule('accounting')) {
            return [
                'enabled' => false,
                'accounts' => [],
                'total_balance' => '0.0000',
                'formatted_total_balance' => $this->formatRupiah('0.0000'),
                'is_total_negative' => false,
                'cash_bank_url' => null,
            ];
        }

        $resolved = $this->resolveFilters($company, $filters);
        $companyId = (int) $company->getKey();
        $summary = $this->computeAccountingCashBankBalance(
            $companyId,
            $resolved['end_date'],
            $resolved['tag_id'],
            $resolved['branch_id'],
        );

        $positiveBase = '0.0000';
        foreach ($summary['accounts'] as $row) {
            if (bccomp($row['balance'], '0.0000', self::MONEY_SCALE) > 0) {
                $positiveBase = bcadd($positiveBase, $row['balance'], self::MONEY_SCALE);
            }
        }

        $rows = [];
        foreach ($summary['accounts'] as $row) {
            $share = bccomp($row['balance'], '0.0000', self::MONEY_SCALE) > 0 && bccomp($positiveBase, '0.0000', self::MONEY_SCALE) > 0
                ? $this->computeRatePercentage($row['balance'], $positiveBase)
                : '0';

            $rows[] = [
                'account_id' => $row['account_id'],
                'code' => $row['code'],
                'name' => $row['name'],
                'balance' => $row['balance'],
                'formatted_balance' => $this->formatRupiah($row['balance']),
                'is_negative' => bccomp($row['balance'], '0.0000', self::MONEY_SCALE) < 0,
                'share_percent' => $share,
                'share_width_style' => 'width: '.$share.'%',
            ];
        }

        return [
            'enabled' => true,
            'accounts' => $rows,
            'total_balance' => $summary['total'],
            'formatted_total_balance' => $this->formatRupiah($summary['total']),
            'is_total_negative' => bccomp($summary['total'], '0.0000', self::MONEY_SCALE) < 0,
            'cash_bank_url' => CashBankPage::getUrl(['tenant' => $company], panel: 'app'),
        ];
    }

    /**
     * Compute a Donut chart breakdown of Sales by Tag/Division (falling back to top Expense Categories when untagged).
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     mode: string,
     *     heading: string,
     *     description: string,
     *     labels: list<string>,
     *     values: list<float>,
     *     colors: list<string>,
     *     items: list<array{label: string, amount: string, formatted_amount: string, share_percent: string, color: string}>,
     *     total: string,
     *     formatted_total: string
     * }
     */
    public function getDivisionOrExpenseBreakdown(Company $company, array $filters = []): array
    {
        $resolved = $this->resolveFilters($company, $filters);
        $companyId = (int) $company->getKey();
        $startStr = $resolved['start_date']->toDateString();
        $endStr = $resolved['end_date']->toDateString();

        $orders = Order::query()
            ->withoutGlobalScopes()
            ->with(['tags' => static fn ($q) => $q->withoutGlobalScopes()])
            ->where('company_id', $companyId)
            ->where('order_status', '!=', OrderStatus::Cancelled->value)
            ->whereDate('created_at', '>=', $startStr)
            ->whereDate('created_at', '<=', $endStr)
            ->when($resolved['branch_id'] !== null, static fn (Builder $q) => $q->where('branch_id', $resolved['branch_id']))
            ->when($resolved['tag_id'] !== null, static fn (Builder $q) => $q->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $resolved['tag_id'])))
            ->get(['id', 'grand_total', 'returned_credit_amount']);

        $divisionBuckets = [];
        $hasTaggedSales = false;

        foreach ($orders as $order) {
            $netOrder = bcsub((string) $order->grand_total, (string) ($order->returned_credit_amount ?? '0.0000'), self::MONEY_SCALE);
            if (bccomp($netOrder, '0.0000', self::MONEY_SCALE) <= 0) {
                continue;
            }

            $tags = $order->tags;
            if ($resolved['tag_id'] !== null) {
                $tags = $tags->where('id', $resolved['tag_id']);
            }

            if ($tags->isNotEmpty()) {
                $hasTaggedSales = true;
                $firstTag = $tags->first();
                $label = $firstTag instanceof Tag ? $firstTag->name : 'Lainnya';
            } else {
                $label = 'Umum / Tanpa Tag';
            }

            $divisionBuckets[$label] = bcadd($divisionBuckets[$label] ?? '0.0000', $netOrder, self::MONEY_SCALE);
        }

        if ($hasTaggedSales && $divisionBuckets !== []) {
            return $this->finalizeDonutBreakdown(
                mode: 'division',
                heading: 'Komposisi Penjualan per Divisi',
                description: 'Kontribusi omzet per Tag / Divisi pada periode '.$resolved['period_label'].'.',
                buckets: $divisionBuckets,
            );
        }

        /** Fallback to Expense & Purchase category breakdown when no sales tags exist in the filtered window. */
        $expenseBuckets = [];

        $expenses = Expense::query()
            ->withoutGlobalScopes()
            ->with(['expenseAccount' => static fn ($q) => $q->withoutGlobalScopes()])
            ->where('company_id', $companyId)
            ->whereDate('expense_date', '>=', $startStr)
            ->whereDate('expense_date', '<=', $endStr)
            ->when($resolved['branch_id'] !== null, static fn (Builder $q) => $q->where('branch_id', $resolved['branch_id']))
            ->when($resolved['tag_id'] !== null, static fn (Builder $q) => $q->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $resolved['tag_id'])))
            ->get(['expense_account_id', 'amount']);

        foreach ($expenses as $expense) {
            $label = $expense->expenseAccount?->name ?? 'Biaya Operasional';
            $expenseBuckets[$label] = bcadd($expenseBuckets[$label] ?? '0.0000', (string) $expense->amount, self::MONEY_SCALE);
        }

        $bills = PurchaseBill::query()
            ->withoutGlobalScopes()
            ->with(['expenseAccount' => static fn ($q) => $q->withoutGlobalScopes()])
            ->where('company_id', $companyId)
            ->where('status', '!=', PurchaseBillStatus::Cancelled->value)
            ->whereDate('bill_date', '>=', $startStr)
            ->whereDate('bill_date', '<=', $endStr)
            ->when($resolved['branch_id'] !== null, static fn (Builder $q) => $q->where('branch_id', $resolved['branch_id']))
            ->when($resolved['tag_id'] !== null, static fn (Builder $q) => $q->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $resolved['tag_id'])))
            ->get(['expense_account_id', 'grand_total', 'returned_credit_amount']);

        foreach ($bills as $bill) {
            $netBill = bcsub((string) $bill->grand_total, (string) ($bill->returned_credit_amount ?? '0.0000'), self::MONEY_SCALE);
            if (bccomp($netBill, '0.0000', self::MONEY_SCALE) <= 0) {
                continue;
            }

            $label = $bill->expenseAccount?->name ?? 'Pembelian Supplier';
            $expenseBuckets[$label] = bcadd($expenseBuckets[$label] ?? '0.0000', $netBill, self::MONEY_SCALE);
        }

        if ($expenseBuckets !== []) {
            return $this->finalizeDonutBreakdown(
                mode: 'expense',
                heading: 'Biaya Terbesar per Kategori',
                description: 'Distribusi biaya operasional & pembelian periode '.$resolved['period_label'].'.',
                buckets: $expenseBuckets,
            );
        }

        return $this->finalizeDonutBreakdown(
            mode: 'division',
            heading: 'Komposisi Penjualan per Divisi',
            description: 'Kontribusi omzet per Tag / Divisi pada periode '.$resolved['period_label'].'.',
            buckets: $divisionBuckets,
        );
    }

    /**
     * Build the Kledo Watchlist Accounts table comparing Selected Period vs Year-to-Date (YTD) balances via bcmath.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     enabled: bool,
     *     period_label: string,
     *     ytd_label: string,
     *     rows: list<array{
     *         account_id: int,
     *         code: string,
     *         name: string,
     *         category_label: string,
     *         category_color: string,
     *         period_amount: string,
     *         formatted_period_amount: string,
     *         is_period_negative: bool,
     *         ytd_amount: string,
     *         formatted_ytd_amount: string,
     *         is_ytd_negative: bool
     *     }>
     * }
     */
    public function getWatchlistAccounts(Company $company, array $filters = []): array
    {
        $resolved = $this->resolveFilters($company, $filters);

        if (! $company->hasActiveModule('accounting')) {
            return [
                'enabled' => false,
                'period_label' => $resolved['period_label'],
                'ytd_label' => 'YTD '.$resolved['end_date']->year,
                'rows' => [],
            ];
        }

        $companyId = (int) $company->getKey();
        $accounts = Account::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where(static function (Builder $q): void {
                $q->whereIn('code', self::WATCHLIST_CODES)
                    ->orWhere('is_cash_bank', true);
            })
            ->orderBy('code')
            ->limit(10)
            ->get();

        if ($accounts->isEmpty()) {
            return [
                'enabled' => true,
                'period_label' => $resolved['period_label'],
                'ytd_label' => 'YTD '.$resolved['end_date']->year,
                'rows' => [],
            ];
        }

        $accountIds = $accounts->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        $ytdStart = $resolved['end_date']->startOfYear();

        $periodSums = $this->aggregateJournalByAccount(
            $companyId,
            $accountIds,
            $resolved['start_date']->toDateString(),
            $resolved['end_date']->toDateString(),
            $resolved['tag_id'],
            $resolved['branch_id'],
        );

        $ytdSums = $this->aggregateJournalByAccount(
            $companyId,
            $accountIds,
            $ytdStart->toDateString(),
            $resolved['end_date']->toDateString(),
            $resolved['tag_id'],
            $resolved['branch_id'],
        );

        $cumulativeSums = $this->aggregateJournalByAccount(
            $companyId,
            $accountIds,
            null,
            $resolved['end_date']->toDateString(),
            $resolved['tag_id'],
            $resolved['branch_id'],
        );

        $rows = [];
        foreach ($accounts as $account) {
            $id = (int) $account->getKey();
            $pTotals = $periodSums[$id] ?? ['debit' => '0.0000', 'credit' => '0.0000'];

            /** Balance-sheet accounts show cumulative balance as of end date in YTD; P&L accounts show Jan 1..end date. */
            $isBalanceSheet = in_array($account->type, [AccountType::Asset, AccountType::Liability, AccountType::Equity], true);
            $yTotals = $isBalanceSheet
                ? ($cumulativeSums[$id] ?? ['debit' => '0.0000', 'credit' => '0.0000'])
                : ($ytdSums[$id] ?? ['debit' => '0.0000', 'credit' => '0.0000']);

            $periodAmount = $account->normal_balance === NormalBalance::Debit
                ? bcsub($pTotals['debit'], $pTotals['credit'], self::MONEY_SCALE)
                : bcsub($pTotals['credit'], $pTotals['debit'], self::MONEY_SCALE);

            $ytdAmount = $account->normal_balance === NormalBalance::Debit
                ? bcsub($yTotals['debit'], $yTotals['credit'], self::MONEY_SCALE)
                : bcsub($yTotals['credit'], $yTotals['debit'], self::MONEY_SCALE);

            [$categoryLabel, $categoryColor] = $this->accountCategoryMeta($account->type);

            $rows[] = [
                'account_id' => $id,
                'code' => $account->code,
                'name' => $account->name,
                'category_label' => $categoryLabel,
                'category_color' => $categoryColor,
                'period_amount' => $periodAmount,
                'formatted_period_amount' => $this->formatRupiah($periodAmount),
                'is_period_negative' => bccomp($periodAmount, '0.0000', self::MONEY_SCALE) < 0,
                'ytd_amount' => $ytdAmount,
                'formatted_ytd_amount' => $this->formatRupiah($ytdAmount),
                'is_ytd_negative' => bccomp($ytdAmount, '0.0000', self::MONEY_SCALE) < 0,
            ];
        }

        return [
            'enabled' => true,
            'period_label' => $resolved['period_label'],
            'ytd_label' => 'YTD '.$resolved['end_date']->year,
            'rows' => $rows,
        ];
    }

    /**
     * Compile operational alerts: up to 5 nearest due/overdue AR & AP bills and (when inventory is active) up to 5 low-stock items.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     has_inventory: bool,
     *     overdue_count: int,
     *     upcoming_bills: list<array{
     *         type_label: string,
     *         type_color: string,
     *         document_number: string,
     *         contact_name: string,
     *         due_date_label: string,
     *         status_label: string,
     *         status_color: string,
     *         is_overdue: bool,
     *         formatted_amount: string,
     *         url: string
     *     }>,
     *     low_stock_count: int,
     *     low_stocks: list<array{
     *         product_name: string,
     *         sku: string,
     *         branch_name: string,
     *         quantity_label: string,
     *         min_alert_label: string,
     *         is_out_of_stock: bool
     *     }>,
     *     inventory_url: string|null,
     *     adjustment_url: string|null
     * }
     */
    public function getOperationalAlerts(Company $company, array $filters = []): array
    {
        $resolved = $this->resolveFilters($company, $filters);
        $companyId = (int) $company->getKey();
        $today = Carbon::now()->startOfDay();
        $entries = [];

        $orders = Order::query()
            ->withoutGlobalScopes()
            ->with([
                'contact' => static fn ($q) => $q->withoutGlobalScopes(),
                'payments' => static fn ($q) => $q->withoutGlobalScopes()
                    ->where('status', PaymentTransactionStatus::Paid->value),
            ])
            ->where('company_id', $companyId)
            ->where('order_status', '!=', OrderStatus::Cancelled->value)
            ->whereIn('payment_status', [PaymentStatus::Unpaid->value, PaymentStatus::Partial->value])
            ->when($resolved['branch_id'] !== null, static fn (Builder $q) => $q->where('branch_id', $resolved['branch_id']))
            ->when($resolved['tag_id'] !== null, static fn (Builder $q) => $q->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $resolved['tag_id'])))
            ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END, due_date ASC')
            ->limit(10)
            ->get();

        foreach ($orders as $order) {
            $paid = '0.0000';
            foreach ($order->payments as $payment) {
                $paid = bcadd($paid, (string) $payment->amount, self::MONEY_SCALE);
            }

            $settled = bcadd($paid, (string) ($order->returned_credit_amount ?? '0.0000'), self::MONEY_SCALE);
            $remaining = bcsub((string) $order->grand_total, $settled, self::MONEY_SCALE);
            if (bccomp($remaining, '0.0000', self::MONEY_SCALE) <= 0) {
                continue;
            }

            $dueDate = ($order->due_date ?? $order->created_at)?->copy()->startOfDay() ?? $today;
            $daysDiff = (int) $today->diffInDays($dueDate, false);
            $isOverdue = $daysDiff < 0;

            $entries[] = [
                'sort_date' => $dueDate->toDateString(),
                'type_label' => 'Piutang',
                'type_color' => 'info',
                'document_number' => $order->order_number,
                'contact_name' => $order->contact?->name ?? 'Pelanggan Umum',
                'due_date_label' => $dueDate->format('d M Y'),
                'status_label' => $this->formatDueStatusLabel($daysDiff),
                'status_color' => $isOverdue ? 'danger' : ($daysDiff <= 3 ? 'warning' : 'gray'),
                'is_overdue' => $isOverdue,
                'formatted_amount' => $this->formatRupiah($remaining),
                'url' => OrderResource::getUrl('view', ['record' => $order, 'tenant' => $company], panel: 'app'),
            ];
        }

        $bills = PurchaseBill::query()
            ->withoutGlobalScopes()
            ->with(['contact' => static fn ($q) => $q->withoutGlobalScopes()])
            ->where('company_id', $companyId)
            ->whereIn('status', [PurchaseBillStatus::Unpaid->value, PurchaseBillStatus::Partial->value])
            ->when($resolved['branch_id'] !== null, static fn (Builder $q) => $q->where('branch_id', $resolved['branch_id']))
            ->when($resolved['tag_id'] !== null, static fn (Builder $q) => $q->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $resolved['tag_id'])))
            ->orderBy('due_date')
            ->limit(10)
            ->get();

        foreach ($bills as $bill) {
            $remaining = $bill->remainingAmount();
            if (bccomp($remaining, '0.0000', self::MONEY_SCALE) <= 0) {
                continue;
            }

            $dueDate = ($bill->due_date ?? $bill->bill_date)?->copy()->startOfDay() ?? $today;
            $daysDiff = (int) $today->diffInDays($dueDate, false);
            $isOverdue = $daysDiff < 0;

            $entries[] = [
                'sort_date' => $dueDate->toDateString(),
                'type_label' => 'Utang',
                'type_color' => 'warning',
                'document_number' => $bill->bill_number,
                'contact_name' => $bill->contact?->name ?? 'Supplier',
                'due_date_label' => $dueDate->format('d M Y'),
                'status_label' => $this->formatDueStatusLabel($daysDiff),
                'status_color' => $isOverdue ? 'danger' : ($daysDiff <= 3 ? 'warning' : 'gray'),
                'is_overdue' => $isOverdue,
                'formatted_amount' => $this->formatRupiah($remaining),
                'url' => PurchaseBillResource::getUrl('view', ['record' => $bill, 'tenant' => $company], panel: 'app'),
            ];
        }

        usort($entries, static fn (array $a, array $b): int => strcmp($a['sort_date'], $b['sort_date']));
        $overdueCount = count(array_filter($entries, static fn (array $e): bool => $e['is_overdue']));
        $upcomingBills = array_map(static function (array $entry): array {
            unset($entry['sort_date']);

            return $entry;
        }, array_slice($entries, 0, 5));

        $hasInventory = $company->hasActiveModule('inventory');
        $lowStocks = [];
        $lowStockCount = 0;

        if ($hasInventory) {
            $lowStockBase = InventoryStock::query()
                ->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereColumn('quantity', '<=', 'min_stock_alert')
                ->when($resolved['branch_id'] !== null, static fn (Builder $q) => $q->where('branch_id', $resolved['branch_id']));

            $lowStockCount = (clone $lowStockBase)->count();

            $stockRows = (clone $lowStockBase)
                ->with([
                    'branch' => static fn ($q) => $q->withoutGlobalScopes(),
                    'variant' => static fn ($q) => $q->withoutGlobalScopes()
                        ->with(['product' => static fn ($pq) => $pq->withoutGlobalScopes()]),
                ])
                ->orderBy('quantity')
                ->limit(5)
                ->get();

            foreach ($stockRows as $stock) {
                $qty = (string) $stock->quantity;
                $minAlert = (string) $stock->min_stock_alert;

                $lowStocks[] = [
                    'product_name' => $stock->variant?->product?->name ?? $stock->variant?->name ?? 'Produk',
                    'sku' => $stock->variant?->sku ?? '-',
                    'branch_name' => $stock->branch?->name ?? 'Utama',
                    'quantity_label' => $this->formatQuantity($qty),
                    'min_alert_label' => $this->formatQuantity($minAlert),
                    'is_out_of_stock' => bccomp($qty, '0.00', 2) <= 0,
                ];
            }
        }

        return [
            'has_inventory' => $hasInventory,
            'overdue_count' => $overdueCount,
            'upcoming_bills' => $upcomingBills,
            'low_stock_count' => $lowStockCount,
            'low_stocks' => $lowStocks,
            'inventory_url' => $hasInventory ? InventoryStockResource::getUrl('index', ['tenant' => $company], panel: 'app') : null,
            'adjustment_url' => $hasInventory ? StockAdjustmentResource::getUrl('create', ['tenant' => $company], panel: 'app') : null,
        ];
    }

    /**
     * Build strictly role-safe operational summaries for Cashier and WarehouseStaff without exposing company P&L or balances.
     *
     * @return array{
     *     cashier_metrics: array{
     *         has_open_shift: bool,
     *         shift_status_label: string,
     *         shift_status_color: string,
     *         today_orders_count: int,
     *         today_sales_formatted: string
     *     },
     *     warehouse_metrics: array{
     *         low_stock_count: int,
     *         pending_po_count: int,
     *         pending_po_url: string|null,
     *         adjustment_url: string|null
     *     }
     * }
     */
    public function getStaffOperationalSummary(Company $company, User $user): array
    {
        $companyId = (int) $company->getKey();
        $todayStr = Carbon::now()->toDateString();

        $openShift = PosShift::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('user_id', $user->getKey())
            ->where('status', PosShiftStatus::Open->value)
            ->latest('opened_at')
            ->first();

        $todayPosOrders = Order::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('channel', OrderChannel::Pos->value)
            ->where('order_status', '!=', OrderStatus::Cancelled->value)
            ->whereDate('created_at', $todayStr)
            ->when($openShift instanceof PosShift, static fn (Builder $q) => $q->where('pos_shift_id', $openShift->getKey()))
            ->get(['grand_total']);

        $todayPosTotal = '0.0000';
        foreach ($todayPosOrders as $order) {
            $todayPosTotal = bcadd($todayPosTotal, (string) $order->grand_total, self::MONEY_SCALE);
        }

        $hasInventory = $company->hasActiveModule('inventory');
        $lowStockCount = $hasInventory
            ? InventoryStock::query()
                ->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereColumn('quantity', '<=', 'min_stock_alert')
                ->count()
            : 0;

        $pendingPoCount = PurchaseOrder::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('status', [PurchaseOrderStatus::Draft->value, PurchaseOrderStatus::Sent->value])
            ->count();

        return [
            'cashier_metrics' => [
                'has_open_shift' => $openShift instanceof PosShift,
                'shift_status_label' => $openShift instanceof PosShift
                    ? 'Shift Aktif sejak '.$openShift->opened_at->format('H:i')
                    : 'Belum Ada Shift Aktif',
                'shift_status_color' => $openShift instanceof PosShift ? 'success' : 'warning',
                'today_orders_count' => $todayPosOrders->count(),
                'today_sales_formatted' => $this->formatRupiah($todayPosTotal),
            ],
            'warehouse_metrics' => [
                'low_stock_count' => $lowStockCount,
                'pending_po_count' => $pendingPoCount,
                'pending_po_url' => PurchaseOrderResource::getUrl('index', ['tenant' => $company], panel: 'app'),
                'adjustment_url' => $hasInventory ? StockAdjustmentResource::getUrl('create', ['tenant' => $company], panel: 'app') : null,
            ],
        ];
    }

    /**
     * Format a bcmath decimal string into Indonesian Rupiah display text without floating-point casts.
     */
    public function formatRupiah(string $amount): string
    {
        $trimmed = trim($amount);
        if (! preg_match('/^-?\d+(\.\d+)?$/', $trimmed)) {
            return 'Rp 0';
        }

        $isNegative = str_starts_with($trimmed, '-');
        $unsigned = $isNegative ? substr($trimmed, 1) : $trimmed;
        $rounded = bcadd($unsigned, '0.5', 0);
        $groupedInt = strrev(implode('.', str_split(strrev($rounded), 3)));
        $formatted = 'Rp '.$groupedInt;

        return ($isNegative && bccomp($rounded, '0', 0) > 0) ? '-'.$formatted : $formatted;
    }

    /**
     * Resolve start and end dates from the selected period preset or custom user inputs.
     *
     * @param  array<string, mixed>  $filters
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function resolveDateRange(string $preset, array $filters, CarbonImmutable $now): array
    {
        if ($preset === self::PRESET_CUSTOM) {
            $rawStart = $filters['start_date'] ?? null;
            $rawEnd = $filters['end_date'] ?? null;

            $start = is_string($rawStart) && trim($rawStart) !== ''
                ? CarbonImmutable::parse($rawStart)->startOfDay()
                : $now->startOfMonth();

            $end = is_string($rawEnd) && trim($rawEnd) !== ''
                ? CarbonImmutable::parse($rawEnd)->endOfDay()
                : $now->endOfMonth();

            if ($start->gt($end)) {
                [$start, $end] = [$end->startOfDay(), $start->endOfDay()];
            }

            return [$start, $end];
        }

        return match ($preset) {
            self::PRESET_LAST_MONTH => [
                $now->subMonthNoOverflow()->startOfMonth(),
                $now->subMonthNoOverflow()->endOfMonth(),
            ],
            self::PRESET_LAST_3_MONTHS => [
                $now->subMonthsNoOverflow(2)->startOfMonth(),
                $now->endOfMonth(),
            ],
            self::PRESET_LAST_6_MONTHS => [
                $now->subMonthsNoOverflow(5)->startOfMonth(),
                $now->endOfMonth(),
            ],
            self::PRESET_THIS_YEAR => [
                $now->startOfYear(),
                $now->endOfDay(),
            ],
            default => [
                $now->startOfMonth(),
                $now->endOfMonth(),
            ],
        };
    }

    /**
     * Resolve the immediately preceding comparison window matching the selected preset or day span.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function resolvePreviousRange(string $preset, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return match ($preset) {
            self::PRESET_THIS_MONTH, self::PRESET_LAST_MONTH => [
                $start->subMonthNoOverflow()->startOfMonth(),
                $start->subMonthNoOverflow()->endOfMonth(),
            ],
            self::PRESET_LAST_3_MONTHS => [
                $start->subMonthsNoOverflow(3)->startOfMonth(),
                $start->subDay()->endOfDay(),
            ],
            self::PRESET_LAST_6_MONTHS => [
                $start->subMonthsNoOverflow(6)->startOfMonth(),
                $start->subDay()->endOfDay(),
            ],
            self::PRESET_THIS_YEAR => [
                $start->subYear()->startOfYear(),
                $end->subYear()->endOfDay(),
            ],
            default => [
                $start->subDays(max(1, (int) $start->diffInDays($end) + 1))->startOfDay(),
                $start->subDay()->endOfDay(),
            ],
        };
    }

    /**
     * Build monthly or daily time-series bucket metadata matching Kledo's Cash Flow & P&L chart expectations.
     *
     * @param  array<string, mixed>  $resolved
     * @return array{
     *     keys: list<string>,
     *     labels: list<string>,
     *     range_start: CarbonImmutable,
     *     range_end: CarbonImmutable,
     *     is_daily: bool,
     *     description: string
     * }
     */
    private function buildTimeBuckets(array $resolved): array
    {
        /** @var CarbonImmutable $start */
        $start = $resolved['start_date'];
        /** @var CarbonImmutable $end */
        $end = $resolved['end_date'];
        $preset = (string) $resolved['period_preset'];

        /** Use 6-month trend window for This Month & Last 6 Months presets (matching Kledo home dashboard). */
        if (in_array($preset, [self::PRESET_THIS_MONTH, self::PRESET_LAST_6_MONTHS], true)) {
            return $this->buildMonthlyBuckets($end->startOfMonth()->subMonthsNoOverflow(5), $end->endOfMonth(), 'Tren 6 bulan terakhir');
        }

        if ($preset === self::PRESET_LAST_3_MONTHS) {
            return $this->buildMonthlyBuckets($start->startOfMonth(), $end->endOfMonth(), 'Tren 3 bulan terakhir');
        }

        if ($preset === self::PRESET_THIS_YEAR) {
            return $this->buildMonthlyBuckets($start->startOfMonth(), $end->endOfMonth(), 'Tren tahun berjalan (YTD)');
        }

        $daySpan = (int) $start->diffInDays($end) + 1;
        if ($daySpan <= 31) {
            $keys = [];
            $labels = [];
            $cursor = $start->startOfDay();
            $limit = $end->startOfDay();

            while ($cursor->lte($limit)) {
                $keys[] = $cursor->format('Y-m-d');
                $labels[] = $cursor->format('d M');
                $cursor = $cursor->addDay();
            }

            return [
                'keys' => $keys,
                'labels' => $labels,
                'range_start' => $start,
                'range_end' => $end,
                'is_daily' => true,
                'description' => 'Harian '.$resolved['period_label'],
            ];
        }

        return $this->buildMonthlyBuckets($start->startOfMonth(), $end->endOfMonth(), 'Bulanan '.$resolved['period_label']);
    }

    /**
     * Generate contiguous monthly bucket keys and localized short labels between two dates.
     *
     * @return array{
     *     keys: list<string>,
     *     labels: list<string>,
     *     range_start: CarbonImmutable,
     *     range_end: CarbonImmutable,
     *     is_daily: bool,
     *     description: string
     * }
     */
    private function buildMonthlyBuckets(CarbonImmutable $startMonth, CarbonImmutable $endDate, string $description): array
    {
        $keys = [];
        $labels = [];
        $cursor = $startMonth->startOfMonth();
        $endMonth = $endDate->startOfMonth();

        while ($cursor->lte($endMonth)) {
            $keys[] = $cursor->format('Y-m');
            $labels[] = $cursor->translatedFormat('M Y');
            $cursor = $cursor->addMonthNoOverflow();
        }

        return [
            'keys' => $keys,
            'labels' => $labels,
            'range_start' => $startMonth->startOfMonth(),
            'range_end' => $endDate->endOfDay(),
            'is_daily' => false,
            'description' => $description,
        ];
    }

    /**
     * Sum posted Cash & Bank account balances up to endDate using bcmath with optional branch/tag scoping.
     *
     * @return array{
     *     total: string,
     *     account_count: int,
     *     accounts: list<array{account_id: int, code: string, name: string, balance: string}>
     * }
     */
    private function computeAccountingCashBankBalance(
        int $companyId,
        CarbonImmutable $asOfDate,
        ?int $tagId,
        ?int $branchId,
    ): array {
        $cashAccounts = Account::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_cash_bank', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        if ($cashAccounts->isEmpty()) {
            return [
                'total' => '0.0000',
                'account_count' => 0,
                'accounts' => [],
            ];
        }

        $accountIds = $cashAccounts->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        $sums = $this->aggregateJournalByAccount(
            $companyId,
            $accountIds,
            null,
            $asOfDate->toDateString(),
            $tagId,
            $branchId,
        );

        $rows = [];
        $total = '0.0000';

        foreach ($cashAccounts as $account) {
            $id = (int) $account->getKey();
            $entry = $sums[$id] ?? ['debit' => '0.0000', 'credit' => '0.0000'];
            $balance = bcsub($entry['debit'], $entry['credit'], self::MONEY_SCALE);
            $total = bcadd($total, $balance, self::MONEY_SCALE);

            $rows[] = [
                'account_id' => $id,
                'code' => $account->code,
                'name' => $account->name,
                'balance' => $balance,
            ];
        }

        return [
            'total' => $total,
            'account_count' => count($rows),
            'accounts' => $rows,
        ];
    }

    /**
     * Estimate net settled cash for Starter tenants without an active accounting module.
     */
    private function computeStarterEstimatedCash(
        int $companyId,
        CarbonImmutable $asOfDate,
        ?int $tagId,
        ?int $branchId,
    ): string {
        $asOfStr = $asOfDate->toDateString();

        $inflows = Payment::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', PaymentTransactionStatus::Paid->value)
            ->where(static function (Builder $q) use ($asOfStr): void {
                $q->where(static fn (Builder $i) => $i->whereNotNull('paid_at')->whereDate('paid_at', '<=', $asOfStr))
                    ->orWhere(static fn (Builder $i) => $i->whereNull('paid_at')->whereDate('created_at', '<=', $asOfStr));
            })
            ->whereHas('order', static function (Builder $q) use ($companyId, $tagId, $branchId): void {
                $q->withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->where('order_status', '!=', OrderStatus::Cancelled->value)
                    ->when($branchId !== null, static fn (Builder $bq) => $bq->where('branch_id', $branchId))
                    ->when($tagId !== null, static fn (Builder $bq) => $bq->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $tagId)));
            })
            ->get(['amount']);

        $totalIn = '0.0000';
        foreach ($inflows as $payment) {
            $totalIn = bcadd($totalIn, (string) $payment->amount, self::MONEY_SCALE);
        }

        $apOutflows = PurchasePayment::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereDate('payment_date', '<=', $asOfStr)
            ->whereHas('purchaseBill', static function (Builder $q) use ($companyId, $tagId, $branchId): void {
                $q->withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->when($branchId !== null, static fn (Builder $bq) => $bq->where('branch_id', $branchId))
                    ->when($tagId !== null, static fn (Builder $bq) => $bq->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $tagId)));
            })
            ->get(['amount']);

        $totalOut = '0.0000';
        foreach ($apOutflows as $payment) {
            $totalOut = bcadd($totalOut, (string) $payment->amount, self::MONEY_SCALE);
        }

        $paidExpenses = Expense::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', ExpenseStatus::Paid->value)
            ->whereDate('expense_date', '<=', $asOfStr)
            ->when($branchId !== null, static fn (Builder $q) => $q->where('branch_id', $branchId))
            ->when($tagId !== null, static fn (Builder $q) => $q->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $tagId)))
            ->get(['amount']);

        foreach ($paidExpenses as $expense) {
            $totalOut = bcadd($totalOut, (string) $expense->amount, self::MONEY_SCALE);
        }

        return bcsub($totalIn, $totalOut, self::MONEY_SCALE);
    }

    /**
     * Sum net non-cancelled sales order totals in the date window using bcmath.
     */
    private function sumNetSales(
        int $companyId,
        CarbonImmutable $startDate,
        CarbonImmutable $endDate,
        ?int $tagId,
        ?int $branchId,
    ): string {
        $orders = Order::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('order_status', '!=', OrderStatus::Cancelled->value)
            ->whereDate('created_at', '>=', $startDate->toDateString())
            ->whereDate('created_at', '<=', $endDate->toDateString())
            ->when($branchId !== null, static fn (Builder $q) => $q->where('branch_id', $branchId))
            ->when($tagId !== null, static fn (Builder $q) => $q->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $tagId)))
            ->get(['grand_total', 'returned_credit_amount']);

        $total = '0.0000';
        foreach ($orders as $order) {
            $net = bcsub((string) $order->grand_total, (string) ($order->returned_credit_amount ?? '0.0000'), self::MONEY_SCALE);
            if (bccomp($net, '0.0000', self::MONEY_SCALE) > 0) {
                $total = bcadd($total, $net, self::MONEY_SCALE);
            }
        }

        return $total;
    }

    /**
     * Sum operational expenses and net non-cancelled purchase bills in the date window using bcmath.
     */
    private function sumTotalCosts(
        int $companyId,
        CarbonImmutable $startDate,
        CarbonImmutable $endDate,
        ?int $tagId,
        ?int $branchId,
    ): string {
        $total = '0.0000';

        $expenses = Expense::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereDate('expense_date', '>=', $startDate->toDateString())
            ->whereDate('expense_date', '<=', $endDate->toDateString())
            ->when($branchId !== null, static fn (Builder $q) => $q->where('branch_id', $branchId))
            ->when($tagId !== null, static fn (Builder $q) => $q->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $tagId)))
            ->get(['amount']);

        foreach ($expenses as $expense) {
            $total = bcadd($total, (string) $expense->amount, self::MONEY_SCALE);
        }

        $bills = PurchaseBill::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', '!=', PurchaseBillStatus::Cancelled->value)
            ->whereDate('bill_date', '>=', $startDate->toDateString())
            ->whereDate('bill_date', '<=', $endDate->toDateString())
            ->when($branchId !== null, static fn (Builder $q) => $q->where('branch_id', $branchId))
            ->when($tagId !== null, static fn (Builder $q) => $q->whereHas('tags', static fn (Builder $tq) => $tq->withoutGlobalScopes()->where('tags.id', $tagId)))
            ->get(['grand_total', 'returned_credit_amount']);

        foreach ($bills as $bill) {
            $net = bcsub((string) $bill->grand_total, (string) ($bill->returned_credit_amount ?? '0.0000'), self::MONEY_SCALE);
            if (bccomp($net, '0.0000', self::MONEY_SCALE) > 0) {
                $total = bcadd($total, $net, self::MONEY_SCALE);
            }
        }

        return $total;
    }

    /**
     * Sum posted journal debits and credits per account ID within an optional date window and branch/tag filter.
     *
     * @param  list<int>  $accountIds
     * @return array<int, array{debit: string, credit: string}>
     */
    private function aggregateJournalByAccount(
        int $companyId,
        array $accountIds,
        ?string $startDate,
        string $endDate,
        ?int $tagId,
        ?int $branchId,
    ): array {
        if ($accountIds === []) {
            return [];
        }

        $query = JournalItem::query()
            ->withoutGlobalScopes()
            ->select(['acc_journal_items.account_id', 'acc_journal_items.debit', 'acc_journal_items.credit'])
            ->join('acc_journals', 'acc_journals.id', '=', 'acc_journal_items.journal_id')
            ->where('acc_journals.company_id', $companyId)
            ->where('acc_journals.status', JournalStatus::Posted->value)
            ->whereIn('acc_journal_items.account_id', $accountIds)
            ->when($startDate !== null, static fn (Builder $q) => $q->whereDate('acc_journals.journal_date', '>=', $startDate))
            ->whereDate('acc_journals.journal_date', '<=', $endDate)
            ->when($branchId !== null, static fn (Builder $q) => $q->where('acc_journals.branch_id', $branchId));

        if ($tagId !== null) {
            $query->whereExists(static function ($sub) use ($companyId, $tagId): void {
                $sub->selectRaw('1')
                    ->from('taggables')
                    ->whereColumn('taggables.taggable_id', 'acc_journals.id')
                    ->where('taggables.taggable_type', Journal::class)
                    ->where('taggables.company_id', $companyId)
                    ->where('taggables.tag_id', $tagId);
            });
        }

        $aggregated = [];
        foreach ($query->get() as $item) {
            $id = (int) $item->account_id;
            if (! isset($aggregated[$id])) {
                $aggregated[$id] = ['debit' => '0.0000', 'credit' => '0.0000'];
            }

            $aggregated[$id]['debit'] = bcadd($aggregated[$id]['debit'], (string) $item->debit, self::MONEY_SCALE);
            $aggregated[$id]['credit'] = bcadd($aggregated[$id]['credit'], (string) $item->credit, self::MONEY_SCALE);
        }

        return $aggregated;
    }

    /**
     * Compute bcmath percentage change between current and previous periods with semantic trend direction.
     *
     * @return array{percent: string|null, label: string, direction: string}
     */
    private function computeTrendMeta(string $current, string $previous, bool $higherIsBetter): array
    {
        $prevComp = bccomp($previous, '0.0000', self::MONEY_SCALE);
        $currComp = bccomp($current, '0.0000', self::MONEY_SCALE);

        if ($prevComp === 0) {
            if ($currComp === 0) {
                return ['percent' => '0.0', 'label' => 'Stabil dari periode lalu', 'direction' => 'neutral'];
            }

            $direction = ($currComp > 0) === $higherIsBetter ? 'positive' : 'negative';

            return ['percent' => null, 'label' => 'Baru tercatat pada periode ini', 'direction' => $direction];
        }

        $diff = bcsub($current, $previous, self::MONEY_SCALE);
        $absPrev = str_starts_with($previous, '-') ? substr($previous, 1) : $previous;
        $percent = bcmul(bcdiv($diff, $absPrev, 6), '100', 1);
        $diffSign = bccomp($diff, '0.0000', self::MONEY_SCALE);

        if ($diffSign === 0) {
            return ['percent' => '0.0', 'label' => '0,0% vs periode lalu', 'direction' => 'neutral'];
        }

        $prefix = $diffSign > 0 ? '+' : '';
        $direction = ($diffSign > 0) === $higherIsBetter ? 'positive' : 'negative';

        return [
            'percent' => $percent,
            'label' => $prefix.str_replace('.', ',', $percent).'% vs periode lalu',
            'direction' => $direction,
        ];
    }

    /**
     * Compute clamped integer percentage string (0..100) using strict bcmath division.
     */
    private function computeRatePercentage(string $numerator, string $denominator): string
    {
        if (bccomp($denominator, '0.0000', self::MONEY_SCALE) <= 0 || bccomp($numerator, '0.0000', self::MONEY_SCALE) <= 0) {
            return '0';
        }

        $raw = bcmul(bcdiv($numerator, $denominator, 6), '100', 0);
        if (bccomp($raw, '100', 0) > 0) {
            return '100';
        }

        return $raw;
    }

    /**
     * Sort breakdown buckets descending and prepare Donut chart series plus pre-formatted legend items.
     *
     * @param  array<string, string>  $buckets
     * @return array{
     *     mode: string,
     *     heading: string,
     *     description: string,
     *     labels: list<string>,
     *     values: list<float>,
     *     colors: list<string>,
     *     items: list<array{label: string, amount: string, formatted_amount: string, share_percent: string, color: string}>,
     *     total: string,
     *     formatted_total: string
     * }
     */
    private function finalizeDonutBreakdown(string $mode, string $heading, string $description, array $buckets): array
    {
        uasort($buckets, static fn (string $a, string $b): int => bccomp($b, $a, self::MONEY_SCALE));

        $total = '0.0000';
        foreach ($buckets as $amount) {
            $total = bcadd($total, $amount, self::MONEY_SCALE);
        }

        $labels = [];
        $values = [];
        $colors = [];
        $items = [];
        $paletteCount = count(self::DONUT_PALETTE);
        $index = 0;

        foreach (array_slice($buckets, 0, 7, true) as $label => $amount) {
            $color = self::DONUT_PALETTE[$index % $paletteCount];
            $labels[] = $label;
            $values[] = (float) bcadd($amount, '0', 2);
            $colors[] = $color;
            $items[] = [
                'label' => $label,
                'amount' => $amount,
                'formatted_amount' => $this->formatRupiah($amount),
                'share_percent' => $this->computeRatePercentage($amount, $total),
                'color' => $color,
            ];
            $index++;
        }

        return [
            'mode' => $mode,
            'heading' => $heading,
            'description' => $description,
            'labels' => $labels,
            'values' => $values,
            'colors' => $colors,
            'items' => $items,
            'total' => $total,
            'formatted_total' => $this->formatRupiah($total),
        ];
    }

    /**
     * Map an AccountType enum into an Indonesian badge label and semantic Filament color.
     *
     * @return array{0: string, 1: string}
     */
    private function accountCategoryMeta(AccountType $type): array
    {
        return match ($type) {
            AccountType::Asset => ['Aset', 'info'],
            AccountType::Liability => ['Kewajiban', 'warning'],
            AccountType::Equity => ['Ekuitas', 'primary'],
            AccountType::Revenue => ['Pendapatan', 'success'],
            AccountType::Expense => ['Beban', 'danger'],
        };
    }

    /**
     * Format a human-readable Indonesian due status label from signed day offset relative to today.
     */
    private function formatDueStatusLabel(int $daysDiff): string
    {
        if ($daysDiff < 0) {
            return 'Terlambat '.abs($daysDiff).' hari';
        }

        if ($daysDiff === 0) {
            return 'Jatuh tempo hari ini';
        }

        return 'Dalam '.$daysDiff.' hari';
    }

    /**
     * Format a decimal quantity string cleanly without trailing zeroes when whole.
     */
    private function formatQuantity(string $quantity): string
    {
        $normalized = bcadd($quantity, '0', 2);

        return str_ends_with($normalized, '.00')
            ? substr($normalized, 0, -3)
            : str_replace('.', ',', $normalized);
    }
}
