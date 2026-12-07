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
 * Signature Kledo-style dual card widget displaying Accounts Receivable (Tagihan Diterima) and Accounts Payable (Tagihan Dibayar).
 */
class KledoReceivablePayableWidget extends Widget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 2;

    protected static ?bool $isLazyLoaded = false;

    protected int|string|array $columnSpan = 'full';

    /**
     * Pure Zero-PHP Filament 5 Blade view for the AR/AP overview cards.
     *
     * @var view-string
     */
    protected string $view = 'filament.app.widgets.kledo-receivable-payable-widget';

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
                DashboardPreferenceService::WIDGET_RECEIVABLE_PAYABLE,
            );
    }

    /**
     * Prepare pre-formatted AR and AP summary card data strictly for Zero-PHP Blade rendering.
     *
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [
                'receivable' => null,
                'payable' => null,
                'periodLabel' => '',
            ];
        }

        $service = app(KledoDashboardMetricsService::class);
        $filters = $this->pageFilters ?? [];
        $resolved = $service->resolveFilters($tenant, $filters);
        $cards = $service->getReceivablePayableCards($tenant, $filters);

        return [
            'receivable' => $cards['receivable'],
            'payable' => $cards['payable'],
            'periodLabel' => $resolved['period_label'],
        ];
    }
}
