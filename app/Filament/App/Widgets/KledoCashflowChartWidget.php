<?php

declare(strict_types=1);

namespace App\Filament\App\Widgets;

use App\Models\Company;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Auth;
use Modules\Accounting\Services\CashBankService;
use Modules\Platform\Enums\CompanyPermission;

/**
 * Six-month Cash In vs Cash Out comparison bar chart visible only when the accounting module is active.
 */
class KledoCashflowChartWidget extends ChartWidget
{
    protected static ?int $sort = 2;

    protected static ?bool $isLazyLoaded = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $heading = 'Arus Kas 6 Bulan Terakhir';

    protected ?string $description = 'Perbandingan total uang masuk dan uang keluar dari seluruh rekening Kas & Bank.';

    protected ?string $maxHeight = '300px';

    protected ?string $pollingInterval = null;

    /**
     * Display the cashflow chart exclusively for tenants with an active accounting module.
     */
    public static function canView(): bool
    {
        $tenant = Filament::getTenant();
        $user = Auth::user();

        return $tenant instanceof Company
            && $user instanceof User
            && $tenant->hasActiveModule('accounting')
            && $user->hasCompanyPermission($tenant, CompanyPermission::ViewFinancialDashboard);
    }

    /**
     * Render as a vertical grouped bar chart matching Kledo's Cashflow overview.
     */
    protected function getType(): string
    {
        return 'bar';
    }

    /**
     * Fetch the last 6 months of Cash In and Cash Out totals from CashBankService.
     *
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return [
                'datasets' => [],
                'labels' => [],
            ];
        }

        $series = app(CashBankService::class)->getMonthlyCashflowSeries($tenant, 6);

        return [
            'datasets' => [
                [
                    'label' => 'Uang Masuk',
                    'data' => $series['cash_in'],
                    'backgroundColor' => '#10b981',
                    'borderRadius' => 6,
                ],
                [
                    'label' => 'Uang Keluar',
                    'data' => $series['cash_out'],
                    'backgroundColor' => '#f43f5e',
                    'borderRadius' => 6,
                ],
            ],
            'labels' => $series['labels'],
        ];
    }
}

