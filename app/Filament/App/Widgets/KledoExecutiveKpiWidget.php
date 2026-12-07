<?php

declare(strict_types=1);

namespace App\Filament\App\Widgets;

use App\Models\Company;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;
use Modules\Accounting\Services\KledoDashboardMetricsService;
use Modules\Platform\Services\DashboardPreferenceService;

/**
 * Top 4 Kledo-style executive KPI summary cards reactive to Period, Tag/Division, and Branch dashboard filters.
 */
class KledoExecutiveKpiWidget extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 1;

    protected static ?bool $isLazyLoaded = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = null;

    /**
     * Render all 4 KPI cards side-by-side in a balanced 4-column grid on desktop.
     *
     * @return int|array<string, int|null>|null
     */
    protected function getColumns(): int|array|null
    {
        return [
            'default' => 1,
            'sm' => 2,
            'xl' => 4,
        ];
    }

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
                DashboardPreferenceService::WIDGET_EXECUTIVE_KPI,
            );
    }

    /**
     * Compute the 4 filter-aware executive KPI cards strictly from KledoDashboardMetricsService.
     *
     * @return array<int, Stat>
     */
    protected function getStats(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [];
        }

        $summary = app(KledoDashboardMetricsService::class)->getExecutiveKpiSummary($tenant, $this->pageFilters ?? []);

        $salesColor = match ($summary['sales']['trend']) {
            'positive' => 'success',
            'negative' => 'danger',
            default => 'info',
        };

        $salesIcon = match ($summary['sales']['trend']) {
            'positive' => Heroicon::OutlinedArrowTrendingUp,
            'negative' => Heroicon::OutlinedArrowTrendingDown,
            default => Heroicon::OutlinedChartBar,
        };

        $expenseColor = match ($summary['expenses']['trend']) {
            'positive' => 'success',
            'negative' => 'warning',
            default => 'gray',
        };

        $expenseIcon = match ($summary['expenses']['trend']) {
            'positive' => Heroicon::OutlinedArrowTrendingDown,
            'negative' => Heroicon::OutlinedArrowTrendingUp,
            default => Heroicon::OutlinedReceiptPercent,
        };

        return [
            Stat::make('Total Kas & Bank', $summary['cash_bank']['formatted'])
                ->description($summary['cash_bank']['description'])
                ->descriptionIcon(Heroicon::OutlinedBuildingLibrary)
                ->color($summary['cash_bank']['is_negative'] ? 'danger' : 'primary')
                ->extraAttributes(['class' => 'tabular-nums']),

            Stat::make('Total Penjualan', $summary['sales']['formatted'])
                ->description($summary['sales']['delta_label'])
                ->descriptionIcon($salesIcon)
                ->color($salesColor)
                ->extraAttributes(['class' => 'tabular-nums']),

            Stat::make('Total Biaya & Pembelian', $summary['expenses']['formatted'])
                ->description($summary['expenses']['delta_label'])
                ->descriptionIcon($expenseIcon)
                ->color($expenseColor)
                ->extraAttributes(['class' => 'tabular-nums']),

            Stat::make('Estimasi Laba Bersih', $summary['net_profit']['formatted'])
                ->description($summary['net_profit']['margin_label'].' • '.$summary['net_profit']['delta_label'])
                ->descriptionIcon($summary['net_profit']['is_positive'] ? Heroicon::OutlinedBanknotes : Heroicon::OutlinedExclamationTriangle)
                ->color($summary['net_profit']['is_positive'] ? 'success' : 'danger')
                ->extraAttributes(['class' => 'tabular-nums']),
        ];
    }
}
