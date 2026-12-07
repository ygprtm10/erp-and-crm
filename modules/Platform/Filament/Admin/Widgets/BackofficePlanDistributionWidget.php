<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Widgets;

use Filament\Widgets\ChartWidget;
use Modules\Platform\Services\SaasRevenueAnalyticsService;

/**
 * Displays current tenant distribution across Starter, Pro, Elite, Add-On, and Trial Aktif tiers.
 */
class BackofficePlanDistributionWidget extends ChartWidget
{
    /**
     * Position beside the 6-month revenue chart on the right column.
     */
    protected static ?int $sort = 3;

    /**
     * Render immediately on initial Dashboard load without lazy skeleton delay.
     */
    protected static bool $isLazy = false;

    /**
     * Widget heading in Indonesian.
     */
    protected ?string $heading = 'Sebaran Paket Tenant Saat Ini';

    /**
     * Concise explanation of tenant distribution segments.
     */
    protected ?string $description = 'Distribusi seluruh perusahaan berdasarkan paket aktif atau masa trial.';

    /**
     * Limit chart height to match the sibling revenue chart.
     */
    protected ?string $maxHeight = '280px';

    /**
     * Return doughnut chart datasets computed from active company entitlements.
     *
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $counts = app(SaasRevenueAnalyticsService::class)->getPlanDistributionCounts();

        return [
            'datasets' => [
                [
                    'label' => 'Jumlah Perusahaan',
                    'data' => [
                        $counts['starter'],
                        $counts['pro'],
                        $counts['elite'],
                        $counts['trial'],
                        $counts['custom_paid'],
                    ],
                    'backgroundColor' => [
                        '#94a3b8',
                        '#2563eb',
                        '#10b981',
                        '#f59e0b',
                        '#8b5cf6',
                    ],
                ],
            ],
            'labels' => [
                'Starter',
                'Pro',
                'Elite',
                'Trial Aktif',
                'Add-On Berbayar',
            ],
        ];
    }

    /**
     * Return the Chart.js visualization type.
     */
    protected function getType(): string
    {
        return 'doughnut';
    }
}
