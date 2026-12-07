<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Widgets;

use Filament\Widgets\ChartWidget;
use Modules\Platform\Services\SaasRevenueAnalyticsService;

/**
 * Renders the 6-month paid SaaS subscription revenue chart on the /backoffice Dashboard.
 */
class BackofficeRevenueChartWidget extends ChartWidget
{
    /**
     * Position directly below the KPI overview cards on the left column.
     */
    protected static ?int $sort = 2;

    /**
     * Render immediately on initial Dashboard load without lazy skeleton delay.
     */
    protected static bool $isLazy = false;

    /**
     * Widget heading in Indonesian.
     */
    protected ?string $heading = 'Pendapatan Langganan 6 Bulan Terakhir';

    /**
     * Concise explanation of chart data source.
     */
    protected ?string $description = 'Akumulasi tagihan SUB-... berstatus Lunas per bulan (Rp).';

    /**
     * Limit chart height for crisp visual hierarchy.
     */
    protected ?string $maxHeight = '280px';

    /**
     * Return bar chart datasets computed via bcmath by SaasRevenueAnalyticsService.
     *
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $series = app(SaasRevenueAnalyticsService::class)->getLastSixMonthsRevenueSeries();

        return [
            'datasets' => [
                [
                    'label' => 'Pendapatan Lunas (Rp)',
                    'data' => $series['totals'],
                    'backgroundColor' => 'rgba(245, 158, 11, 0.75)',
                    'borderColor' => '#d97706',
                    'borderWidth' => 1,
                    'borderRadius' => 6,
                ],
            ],
            'labels' => $series['labels'],
        ];
    }

    /**
     * Return the Chart.js visualization type.
     */
    protected function getType(): string
    {
        return 'bar';
    }
}
