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
 * Displays running balances for all tenant Cash & Bank accounts with quick link to CashBankPage (Accounting module only).
 */
class KledoCashBankBalancesWidget extends Widget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 5;

    protected static ?bool $isLazyLoaded = false;

    protected int|string|array $columnSpan = 1;

    /**
     * Pure Zero-PHP Filament 5 Blade view for the Cash & Bank accounts breakdown card.
     *
     * @var view-string
     */
    protected string $view = 'filament.app.widgets.kledo-cash-bank-balances-widget';

    /**
     * Display only when the accounting module is active, user has ViewFinancialDashboard permission, and widget is enabled.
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
                DashboardPreferenceService::WIDGET_CASH_BANK_BALANCES,
            );
    }

    /**
     * Prepare pre-formatted Cash & Bank account rows and totals for Zero-PHP Blade rendering.
     *
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [
                'accounts' => [],
                'formattedTotalBalance' => 'Rp 0',
                'isTotalNegative' => false,
                'cashBankUrl' => null,
            ];
        }

        $data = app(KledoDashboardMetricsService::class)->getCashBankAccountsBreakdown($tenant, $this->pageFilters ?? []);

        return [
            'accounts' => $data['accounts'],
            'formattedTotalBalance' => $data['formatted_total_balance'],
            'isTotalNegative' => $data['is_total_negative'],
            'cashBankUrl' => $data['cash_bank_url'],
        ];
    }
}
