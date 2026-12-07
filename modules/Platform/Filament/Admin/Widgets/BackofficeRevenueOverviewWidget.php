<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Widgets;

use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Modules\Platform\Services\SaasRevenueAnalyticsService;

/**
 * Displays top-level SaaS KPIs (monthly revenue, all-time revenue, active companies, and registered users) on /backoffice Dashboard.
 */
class BackofficeRevenueOverviewWidget extends StatsOverviewWidget
{
    /**
     * Render KPI summary cards at the top of the Backoffice Dashboard.
     */
    protected static ?int $sort = 1;

    /**
     * Render immediately on initial Dashboard load without lazy skeleton delay.
     */
    protected static bool $isLazy = false;

    /**
     * Disable automatic polling to keep Backoffice dashboard queries lightweight.
     */
    protected ?string $pollingInterval = null;

    /**
     * Build the 4 bcmath-computed SaaS overview KPI stat cards.
     *
     * @return array<int, Stat>
     */
    protected function getStats(): array
    {
        $metrics = app(SaasRevenueAnalyticsService::class)->getOverviewMetrics();

        return [
            Stat::make('Pendapatan Bulan Ini', $metrics['current_month_revenue_formatted'])
                ->description($metrics['month_change_description'])
                ->descriptionIcon($metrics['month_change_is_positive'] ? Heroicon::OutlinedArrowTrendingUp : Heroicon::OutlinedArrowTrendingDown)
                ->color($metrics['month_change_is_positive'] ? 'success' : 'danger'),
            Stat::make('Total Pendapatan Keseluruhan', $metrics['total_revenue_formatted'])
                ->description("{$metrics['total_paid_invoices']} tagihan langganan lunas")
                ->descriptionIcon(Heroicon::OutlinedBanknotes)
                ->color('primary'),
            Stat::make('Perusahaan Aktif', number_format($metrics['total_companies'], 0, ',', '.'))
                ->description($metrics['companies_breakdown_label'])
                ->descriptionIcon(Heroicon::OutlinedBuildingOffice2)
                ->color('info'),
            Stat::make('Total Pengguna Terdaftar', number_format($metrics['total_users'], 0, ',', '.'))
                ->description("+{$metrics['new_users_last_30_days']} pendaftar baru (30 hari terakhir)")
                ->descriptionIcon(Heroicon::OutlinedUsers)
                ->color('warning'),
        ];
    }
}
