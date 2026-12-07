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
 * Filter-aware Donut chart displaying Sales composition by Tag / Division (or top Expense Categories fallback).
 */
class KledoDivisionBreakdownChartWidget extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 6;

    protected static ?bool $isLazyLoaded = false;

    protected int|string|array $columnSpan = 1;

    protected ?string $maxHeight = '280px';

    protected ?string $pollingInterval = null;

    /**
     * Cached breakdown dataset for the active render cycle.
     *
     * @var array<string, mixed>|null
     */
    private ?array $cachedBreakdown = null;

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
                DashboardPreferenceService::WIDGET_DIVISION_BREAKDOWN,
            );
    }

    /**
     * Return a dynamic heading reflecting whether Division Sales or Expense Categories are displayed.
     */
    public function getHeading(): ?string
    {
        return $this->resolveBreakdown()['heading'] ?? 'Komposisi Penjualan per Divisi';
    }

    /**
     * Return a dynamic description showing the active period and combined total.
     */
    public function getDescription(): ?string
    {
        $data = $this->resolveBreakdown();
        if ($data === null) {
            return 'Distribusi omzet per Tag / Divisi.';
        }

        return $data['description'].' • Total '.$data['formatted_total'];
    }

    /**
     * Render as a clean Donut chart.
     */
    protected function getType(): string
    {
        return 'doughnut';
    }

    /**
     * Build Chart.js Donut datasets strictly from KledoDashboardMetricsService.
     *
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $data = $this->resolveBreakdown();

        if ($data === null || $data['values'] === []) {
            return [
                'datasets' => [
                    [
                        'label' => 'Belum ada data',
                        'data' => [1],
                        'backgroundColor' => ['#e4e4e7'],
                    ],
                ],
                'labels' => ['Belum ada transaksi pada periode ini'],
            ];
        }

        return [
            'datasets' => [
                [
                    'label' => $data['mode'] === 'division' ? 'Penjualan per Divisi' : 'Biaya per Kategori',
                    'data' => $data['values'],
                    'backgroundColor' => $data['colors'],
                    'borderWidth' => 0,
                ],
            ],
            'labels' => $data['labels'],
        ];
    }

    /**
     * Configure clean Donut cutout and bottom legend for balanced visual density.
     *
     * @return array<string, mixed>
     */
    protected function getOptions(): array
    {
        return [
            'cutout' => '62%',
            'plugins' => [
                'legend' => [
                    'position' => 'bottom',
                ],
            ],
        ];
    }

    /**
     * Resolve and memoize the breakdown dataset for the active tenant and filters.
     *
     * @return array<string, mixed>|null
     */
    private function resolveBreakdown(): ?array
    {
        if ($this->cachedBreakdown !== null) {
            return $this->cachedBreakdown;
        }

        $tenant = Filament::getTenant();
        if (! $tenant instanceof Company) {
            return null;
        }

        return $this->cachedBreakdown = app(KledoDashboardMetricsService::class)->getDivisionOrExpenseBreakdown(
            $tenant,
            $this->pageFilters ?? [],
        );
    }
}
