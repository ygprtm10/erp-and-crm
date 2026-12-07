<?php

declare(strict_types=1);

namespace App\Filament\App\Widgets;

use App\Models\Company;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Illuminate\Support\Facades\Auth;
use Modules\Accounting\Services\KledoDashboardMetricsService;
use Modules\Platform\Services\DashboardPreferenceService;

/**
 * Filter-aware Kledo-style Profit & Loss bar chart comparing Sales vs Expenses & Purchases.
 */
class KledoProfitLossChartWidget extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 4;

    protected static ?bool $isLazyLoaded = false;

    protected int|string|array $columnSpan = 1;

    protected ?string $heading = 'Laba Rugi';

    protected ?string $maxHeight = '280px';

    protected ?string $pollingInterval = null;

    /**
     * Cached dataset for the active render cycle to avoid duplicate queries.
     *
     * @var array<string, mixed>|null
     */
    private ?array $cachedChartData = null;

    /**
     * Display exclusively to roles with ViewFinancialDashboard permission when enabled in user display preferences.
     */
    public static function canView(): bool
    {
        $tenant = Filament::getTenant();
        $user = Auth::user();

        return $tenant instanceof Company
            && $user instanceof User
            && app(DashboardPreferenceService::class)->isWidgetVisible(
                $user,
                $tenant,
                DashboardPreferenceService::WIDGET_PROFIT_LOSS_CHART,
            );
    }

    /**
     * Render a dynamic subtitle summarizing Sales, Expenses, and Net Profit totals.
     */
    public function getDescription(): ?string
    {
        $series = $this->resolveSeries();
        if ($series === null) {
            return 'Perbandingan Penjualan terhadap Biaya & Pembelian.';
        }

        return sprintf(
            '%s • Penjualan %s • Biaya %s • Laba %s',
            $series['period_description'],
            $series['formatted_total_sales'],
            $series['formatted_total_expenses'],
            $series['formatted_net_profit'],
        );
    }

    /**
     * Render as a vertical grouped bar chart matching Kledo's Profit & Loss overview.
     */
    protected function getType(): string
    {
        return 'bar';
    }

    /**
     * Build Chart.js datasets for Sales and Costs strictly from KledoDashboardMetricsService.
     *
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $series = $this->resolveSeries();

        if ($series === null) {
            return [
                'datasets' => [],
                'labels' => [],
            ];
        }

        return [
            'datasets' => [
                [
                    'label' => 'Penjualan',
                    'data' => $series['sales'],
                    'backgroundColor' => '#2563eb',
                    'borderRadius' => 6,
                ],
                [
                    'label' => 'Biaya & Pembelian',
                    'data' => $series['expenses'],
                    'backgroundColor' => '#f59e0b',
                    'borderRadius' => 6,
                ],
            ],
            'labels' => $series['labels'],
        ];
    }

    /**
     * Resolve and memoize the Profit & Loss chart dataset for the active tenant and filters.
     *
     * @return array<string, mixed>|null
     */
    private function resolveSeries(): ?array
    {
        if ($this->cachedChartData !== null) {
            return $this->cachedChartData;
        }

        $tenant = Filament::getTenant();
        if (! $tenant instanceof Company) {
            return null;
        }

        return $this->cachedChartData = app(KledoDashboardMetricsService::class)->getProfitLossChartData(
            $tenant,
            $this->pageFilters ?? [],
        );
    }
}
