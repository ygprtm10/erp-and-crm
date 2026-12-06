<?php

declare(strict_types=1);

namespace App\Filament\App\Widgets;

use App\Models\Company;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Modules\Accounting\Services\CashBankService;
use Modules\Accounting\Services\FinancialReportService;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Enums\PurchaseBillStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\PurchaseBill;

/**
 * Kledo-style executive KPI summary cards covering Cash & Bank, AR, AP, and Current-Month Net Profit.
 */
class KledoFinancialOverviewWidget extends StatsOverviewWidget
{
    private const MONEY_SCALE = 4;

    protected static ?int $sort = 1;

    protected static ?bool $isLazyLoaded = false;

    protected ?string $pollingInterval = null;

    /**
     * Restrict financial KPI cards exclusively to tenant roles holding ViewFinancialDashboard permission.
     */
    public static function canView(): bool
    {
        $tenant = Filament::getTenant();
        $user = Auth::user();

        return $tenant instanceof Company
            && $user instanceof User
            && $user->hasCompanyPermission($tenant, CompanyPermission::ViewFinancialDashboard);
    }

    /**
     * Build module-aware financial KPI stat cards strictly using bcmath calculations.
     *
     * @return array<int, Stat>
     */
    protected function getStats(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [];
        }

        $hasAccounting = $tenant->hasActiveModule('accounting');
        $stats = [];

        if ($hasAccounting) {
            $cashSummary = app(CashBankService::class)->getAccountBalances($tenant);
            $accountCount = count($cashSummary['accounts']);
            $isNegativeCash = bccomp($cashSummary['total_balance'], '0.0000', self::MONEY_SCALE) < 0;

            $stats[] = Stat::make('Total Saldo Kas & Bank', $cashSummary['formatted_total_balance'])
                ->description($accountCount > 0 ? "{$accountCount} rekening Kas & Bank aktif" : 'Belum ada rekening Kas & Bank')
                ->descriptionIcon(Heroicon::OutlinedBuildingLibrary)
                ->color($isNegativeCash ? 'danger' : 'primary')
                ->extraAttributes(['class' => 'tabular-nums']);
        }

        $receivables = $this->summarizeReceivables($tenant);
        $stats[] = Stat::make('Piutang Belum Dibayar', $this->formatRupiah($receivables['total']))
            ->description($receivables['overdue_count'] > 0
                ? "{$receivables['overdue_count']} tagihan melewati jatuh tempo"
                : ($receivables['open_count'] > 0 ? "{$receivables['open_count']} tagihan aktif belum lunas" : 'Tidak ada piutang tertunggak'))
            ->descriptionIcon(Heroicon::OutlinedDocumentText)
            ->color($receivables['overdue_count'] > 0 ? 'warning' : 'info')
            ->extraAttributes(['class' => 'tabular-nums']);

        $payables = $this->summarizePayables($tenant);
        $stats[] = Stat::make('Utang Belum Dibayar', $this->formatRupiah($payables['total']))
            ->description($payables['overdue_count'] > 0
                ? "{$payables['overdue_count']} tagihan supplier jatuh tempo"
                : ($payables['open_count'] > 0 ? "{$payables['open_count']} tagihan supplier belum lunas" : 'Tidak ada utang tertunggak'))
            ->descriptionIcon(Heroicon::OutlinedShoppingBag)
            ->color($payables['overdue_count'] > 0 ? 'danger' : 'gray')
            ->extraAttributes(['class' => 'tabular-nums']);

        if ($hasAccounting) {
            $monthStart = Carbon::now()->startOfMonth();
            $monthEnd = Carbon::now()->endOfMonth();
            $pnl = app(FinancialReportService::class)->getProfitAndLoss($tenant, $monthStart, $monthEnd);
            $isLoss = bccomp($pnl->netProfit, '0.0000', self::MONEY_SCALE) < 0;

            $stats[] = Stat::make('Laba Bersih Bulan Ini', $this->formatRupiah($pnl->netProfit))
                ->description('Periode '.$monthStart->translatedFormat('F Y'))
                ->descriptionIcon(Heroicon::OutlinedChartBar)
                ->color($isLoss ? 'danger' : 'success')
                ->extraAttributes(['class' => 'tabular-nums']);
        }

        return $stats;
    }

    /**
     * Aggregate unpaid Accounts Receivable totals and overdue count for the active tenant using bcmath.
     *
     * @return array{total: string, open_count: int, overdue_count: int}
     */
    private function summarizeReceivables(Company $company): array
    {
        $today = Carbon::now()->startOfDay();

        $orders = Order::query()
            ->withoutGlobalScope('company')
            ->with(['payments' => static fn ($q) => $q->where('status', PaymentTransactionStatus::Paid->value)])
            ->where('company_id', $company->getKey())
            ->where('order_status', '!=', OrderStatus::Cancelled->value)
            ->whereIn('payment_status', [PaymentStatus::Unpaid->value, PaymentStatus::Partial->value])
            ->get();

        $total = '0.0000';
        $openCount = 0;
        $overdueCount = 0;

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

            $total = bcadd($total, $remaining, self::MONEY_SCALE);
            $openCount++;

            if ($order->due_date !== null && $order->due_date->copy()->startOfDay()->lt($today)) {
                $overdueCount++;
            }
        }

        return [
            'total' => $total,
            'open_count' => $openCount,
            'overdue_count' => $overdueCount,
        ];
    }

    /**
     * Aggregate unpaid Accounts Payable totals and overdue count for the active tenant using bcmath.
     *
     * @return array{total: string, open_count: int, overdue_count: int}
     */
    private function summarizePayables(Company $company): array
    {
        $today = Carbon::now()->startOfDay();

        $bills = PurchaseBill::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->whereIn('status', [PurchaseBillStatus::Unpaid->value, PurchaseBillStatus::Partial->value])
            ->get();

        $total = '0.0000';
        $openCount = 0;
        $overdueCount = 0;

        foreach ($bills as $bill) {
            $remaining = $bill->remainingAmount();
            if (bccomp($remaining, '0.0000', self::MONEY_SCALE) <= 0) {
                continue;
            }

            $total = bcadd($total, $remaining, self::MONEY_SCALE);
            $openCount++;

            if ($bill->due_date !== null && $bill->due_date->copy()->startOfDay()->lt($today)) {
                $overdueCount++;
            }
        }

        return [
            'total' => $total,
            'open_count' => $openCount,
            'overdue_count' => $overdueCount,
        ];
    }

    /**
     * Format a bcmath decimal string into Indonesian Rupiah display text.
     */
    private function formatRupiah(string $amount): string
    {
        $isNegative = str_starts_with($amount, '-');
        $absolute = $isNegative ? substr($amount, 1) : $amount;
        $formatted = 'Rp '.number_format((float) $absolute, 0, ',', '.');

        return $isNegative ? '-'.$formatted : $formatted;
    }
}
