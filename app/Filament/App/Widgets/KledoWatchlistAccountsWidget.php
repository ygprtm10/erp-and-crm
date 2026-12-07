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
 * Signature Kledo Watchlist Accounts table comparing Selected Period vs Year-to-Date balances for key COA accounts.
 */
class KledoWatchlistAccountsWidget extends Widget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 7;

    protected static ?bool $isLazyLoaded = false;

    protected int|string|array $columnSpan = 'full';

    /**
     * Pure Zero-PHP Filament 5 Blade view for the Watchlist Accounts table.
     *
     * @var view-string
     */
    protected string $view = 'filament.app.widgets.kledo-watchlist-accounts-widget';

    /**
     * Display only when the accounting module is active, user holds ViewFinancialDashboard permission, and widget is visible.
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
                DashboardPreferenceService::WIDGET_WATCHLIST_ACCOUNTS,
            );
    }

    /**
     * Prepare pre-formatted Watchlist Account rows and period labels for Zero-PHP Blade rendering.
     *
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [
                'periodLabel' => '',
                'ytdLabel' => 'YTD',
                'rows' => [],
            ];
        }

        $data = app(KledoDashboardMetricsService::class)->getWatchlistAccounts($tenant, $this->pageFilters ?? []);

        return [
            'periodLabel' => $data['period_label'],
            'ytdLabel' => $data['ytd_label'],
            'rows' => $data['rows'],
        ];
    }
}
