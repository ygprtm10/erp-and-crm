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
 * Filter-aware Kledo-style Cash Flow grouped bar chart comparing Cash In vs Cash Out.
 */
class KledoCashFlowChartWidget extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 3;

    protected static ?bool $isLazyLoaded = false;

    protected int|string|array $columnSpan = 1;

    protected ?string $heading = 'Arus Kas';

    protected ?string $maxHeight = '280px';

    protected ?string $pollingInterval = null;

    /**
     * Cached dataset for the active Livewire render cycle to avoid duplicate queries between description and chart data.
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
                DashboardPreferenceService::WIDGET_CASH_FLOW_CHART,
            );
    }

    /**
     * Render a dynamic subtitle summarizing Cash In, Cash Out, and Net Cash Flow totals.
     */
    public function getDescription(): ?string
    {
        $series = $this->resolveSeries();
        if ($series === null) {
            return 'Perbandingan Kas Masuk dan Kas Keluar.';
        }

        return sprintf(
            '%s • Masuk %s • Keluar %s • Bersih %s',
            $series['period_description'],
            $series['formatted_total_in'],
            $series['formatted_total_out'],
            $series['formatted_net_cash_flow'],
        );
    }

    /**
     * Render as a vertical grouped bar chart matching Kledo's Cash Flow panel.
     */
    protected function getType(): string
    {
        return 'bar';
    }

    /**
     * Build Chart.js datasets for Cash In and Cash Out strictly from KledoDashboardMetricsService.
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
                    'label' => 'Kas Masuk',
                    'data' => $series['cash_in'],
                    'backgroundColor' => '#10b981',
                    'borderRadius' => 6,
                ],
                [
                    'label' => 'Kas Keluar',
                    'data' => $series['cash_out'],
                    'backgroundColor' => '#f43f5e',
                    'borderRadius' => 6,
                ],
            ],
            'labels' => $series['labels'],
        ];
    }

    /**
     * Resolve and memoize the Cash Flow chart series for the current tenant and active page filters.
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

        return $this->cachedChartData = app(KledoDashboardMetricsService::class)->getCashFlowChartData(
            $tenant,
            $this->pageFilters ?? [],
        );
    }
}
