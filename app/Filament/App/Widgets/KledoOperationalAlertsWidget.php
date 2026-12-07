<?php

declare(strict_types=1);

namespace App\Filament\App\Widgets;

use App\Models\Company;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;
use Modules\Accounting\Services\KledoDashboardMetricsService;
use Modules\Platform\Services\DashboardPreferenceService;

/**
 * Operational alerts widget showing nearest due/overdue AR & AP invoices and (when inventory is active) low-stock alerts.
 */
class KledoOperationalAlertsWidget extends Widget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 8;

    protected static ?bool $isLazyLoaded = false;

    protected int|string|array $columnSpan = 'full';

    /**
     * Pure Zero-PHP Filament 5 Blade view for operational due-bill and low-stock alerts.
     *
     * @var view-string
     */
    protected string $view = 'filament.app.widgets.kledo-operational-alerts-widget';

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
                DashboardPreferenceService::WIDGET_OPERATIONAL_ALERTS,
            );
    }

    /**
     * Prepare pre-formatted due-bill and low-stock lists for Zero-PHP Blade rendering.
     *
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [
                'hasInventory' => false,
                'overdueCount' => 0,
                'upcomingBills' => [],
                'lowStockCount' => 0,
                'lowStocks' => [],
                'inventoryUrl' => null,
                'adjustmentUrl' => null,
            ];
        }

        $data = app(KledoDashboardMetricsService::class)->getOperationalAlerts($tenant, $this->pageFilters ?? []);

        return [
            'hasInventory' => $data['has_inventory'],
            'overdueCount' => $data['overdue_count'],
            'upcomingBills' => $data['upcoming_bills'],
            'lowStockCount' => $data['low_stock_count'],
            'lowStocks' => $data['low_stocks'],
            'inventoryUrl' => $data['inventory_url'],
            'adjustmentUrl' => $data['adjustment_url'],
        ];
    }
}
