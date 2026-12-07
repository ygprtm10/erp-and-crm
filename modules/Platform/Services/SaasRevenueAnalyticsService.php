<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasSubscription;

/**
 * Computes bcmath-accurate SaaS revenue KPIs, 6-month revenue series, and tenant plan distribution for the /backoffice Dashboard.
 */
class SaasRevenueAnalyticsService
{
    private const MONEY_SCALE = 4;

    /**
     * Inject SaasCatalogPricingService for consistent Rupiah currency formatting.
     */
    public function __construct(
        private readonly SaasCatalogPricingService $catalogPricingService,
    ) {}

    /**
     * Compute top-level SaaS KPI metrics strictly using bcmath.
     *
     * @return array{
     *     current_month_revenue: string,
     *     current_month_revenue_formatted: string,
     *     previous_month_revenue: string,
     *     month_change_description: string,
     *     month_change_is_positive: bool,
     *     total_revenue: string,
     *     total_revenue_formatted: string,
     *     total_paid_invoices: int,
     *     total_companies: int,
     *     paid_companies: int,
     *     trial_companies: int,
     *     starter_companies: int,
     *     companies_breakdown_label: string,
     *     total_users: int,
     *     new_users_last_30_days: int
     * }
     */
    public function getOverviewMetrics(): array
    {
        $now = now();
        $currentMonthStart = $now->copy()->startOfMonth();
        $currentMonthEnd = $now->copy()->endOfMonth();
        $previousMonthStart = $now->copy()->subMonthNoOverflow()->startOfMonth();
        $previousMonthEnd = $now->copy()->subMonthNoOverflow()->endOfMonth();

        $paidInvoices = Schema::hasTable('saas_subscriptions')
            ? SaasSubscription::query()
                ->withoutGlobalScope('company')
                ->where('status', SubscriptionStatus::Paid->value)
                ->get(['amount', 'paid_at', 'created_at'])
            : collect();

        $totalRevenue = '0.0000';
        $currentMonthRevenue = '0.0000';
        $previousMonthRevenue = '0.0000';

        foreach ($paidInvoices as $invoice) {
            $amount = bcadd((string) $invoice->amount, '0', self::MONEY_SCALE);
            $totalRevenue = bcadd($totalRevenue, $amount, self::MONEY_SCALE);

            /** @var Carbon|null $paidDate */
            $paidDate = $invoice->paid_at ?? $invoice->created_at;
            if (! $paidDate instanceof Carbon) {
                continue;
            }

            if ($paidDate->betweenIncluded($currentMonthStart, $currentMonthEnd)) {
                $currentMonthRevenue = bcadd($currentMonthRevenue, $amount, self::MONEY_SCALE);
            } elseif ($paidDate->betweenIncluded($previousMonthStart, $previousMonthEnd)) {
                $previousMonthRevenue = bcadd($previousMonthRevenue, $amount, self::MONEY_SCALE);
            }
        }

        $delta = bcsub($currentMonthRevenue, $previousMonthRevenue, self::MONEY_SCALE);
        $isPositive = bccomp($delta, '0.0000', self::MONEY_SCALE) >= 0;

        if (bccomp($previousMonthRevenue, '0.0000', self::MONEY_SCALE) > 0) {
            $absDelta = ltrim($delta, '-');
            $percent = bcdiv(bcmul($absDelta, '100', self::MONEY_SCALE), $previousMonthRevenue, 1);
            $sign = $isPositive ? '+' : '-';
            $monthChangeDescription = "{$sign}{$percent}% dibanding bulan lalu";
        } else {
            $deltaFormatted = $this->catalogPricingService->formatRupiah(ltrim($delta, '-'));
            $monthChangeDescription = bccomp($currentMonthRevenue, '0.0000', self::MONEY_SCALE) > 0
                ? "+{$deltaFormatted} dibanding bulan lalu"
                : 'Belum ada transaksi bulan ini';
        }

        $distribution = $this->getPlanDistributionCounts();
        $totalCompanies = $distribution['total_companies'];
        $paidCompanies = $distribution['pro'] + $distribution['elite'] + $distribution['custom_paid'];
        $trialCompanies = $distribution['trial'];
        $starterCompanies = $distribution['starter'];

        $totalUsers = Schema::hasTable('users')
            ? User::query()->where('is_super_admin', false)->count()
            : 0;

        $newUsersLast30Days = Schema::hasTable('users')
            ? User::query()
                ->where('is_super_admin', false)
                ->where('created_at', '>=', $now->copy()->subDays(30))
                ->count()
            : 0;

        return [
            'current_month_revenue' => $currentMonthRevenue,
            'current_month_revenue_formatted' => $this->catalogPricingService->formatRupiah($currentMonthRevenue),
            'previous_month_revenue' => $previousMonthRevenue,
            'month_change_description' => $monthChangeDescription,
            'month_change_is_positive' => $isPositive,
            'total_revenue' => $totalRevenue,
            'total_revenue_formatted' => $this->catalogPricingService->formatRupiah($totalRevenue),
            'total_paid_invoices' => $paidInvoices->count(),
            'total_companies' => $totalCompanies,
            'paid_companies' => $paidCompanies,
            'trial_companies' => $trialCompanies,
            'starter_companies' => $starterCompanies,
            'companies_breakdown_label' => "{$paidCompanies} Berbayar • {$trialCompanies} Trial Aktif • {$starterCompanies} Starter",
            'total_users' => $totalUsers,
            'new_users_last_30_days' => $newUsersLast30Days,
        ];
    }

    /**
     * Build 6-month paid subscription revenue chart series strictly aggregated with bcmath.
     *
     * @return array{labels: list<string>, totals: list<int>}
     */
    public function getLastSixMonthsRevenueSeries(): array
    {
        $now = now();
        $buckets = [];

        for ($offset = 5; $offset >= 0; $offset--) {
            $month = $now->copy()->subMonthsNoOverflow($offset)->startOfMonth();
            $key = $month->format('Y-m');
            $buckets[$key] = [
                'label' => $month->copy()->locale('id')->translatedFormat('M Y'),
                'total' => '0.0000',
            ];
        }

        if (Schema::hasTable('saas_subscriptions')) {
            $earliest = $now->copy()->subMonthsNoOverflow(5)->startOfMonth();
            $invoices = SaasSubscription::query()
                ->withoutGlobalScope('company')
                ->where('status', SubscriptionStatus::Paid->value)
                ->where(static function ($query) use ($earliest): void {
                    $query->where('paid_at', '>=', $earliest)
                        ->orWhere(static function ($fallback) use ($earliest): void {
                            $fallback->whereNull('paid_at')->where('created_at', '>=', $earliest);
                        });
                })
                ->get(['amount', 'paid_at', 'created_at']);

            foreach ($invoices as $invoice) {
                /** @var Carbon|null $paidDate */
                $paidDate = $invoice->paid_at ?? $invoice->created_at;
                if (! $paidDate instanceof Carbon) {
                    continue;
                }

                $bucketKey = $paidDate->format('Y-m');
                if (! isset($buckets[$bucketKey])) {
                    continue;
                }

                $buckets[$bucketKey]['total'] = bcadd(
                    $buckets[$bucketKey]['total'],
                    bcadd((string) $invoice->amount, '0', self::MONEY_SCALE),
                    self::MONEY_SCALE,
                );
            }
        }

        $labels = [];
        $totals = [];

        foreach ($buckets as $bucket) {
            $labels[] = $bucket['label'];
            $totals[] = (int) bcadd($bucket['total'], '0.5', 0);
        }

        return [
            'labels' => $labels,
            'totals' => $totals,
        ];
    }

    /**
     * Count active companies grouped into Starter, Pro, Elite, Custom Paid, and Trial Aktif tiers.
     *
     * @return array{
     *     total_companies: int,
     *     starter: int,
     *     pro: int,
     *     elite: int,
     *     custom_paid: int,
     *     trial: int
     * }
     */
    public function getPlanDistributionCounts(): array
    {
        $counts = [
            'total_companies' => 0,
            'starter' => 0,
            'pro' => 0,
            'elite' => 0,
            'custom_paid' => 0,
            'trial' => 0,
        ];

        if (! Schema::hasTable('companies')) {
            return $counts;
        }

        $companies = Company::query()
            ->with([
                'companyModules' => static fn ($query) => $query
                    ->withoutGlobalScope('company')
                    ->with('module'),
            ])
            ->get();

        $counts['total_companies'] = $companies->count();

        foreach ($companies as $company) {
            $tier = $this->resolveCompanyPlanTier($company);
            $counts[$tier]++;
        }

        return $counts;
    }

    /**
     * Resolve a company's current plan tier key ('starter', 'pro', 'elite', 'custom_paid', or 'trial').
     */
    public function resolveCompanyPlanTier(Company $company): string
    {
        if ($company->hasActivePaidModule()) {
            $entitlements = $company->relationLoaded('companyModules')
                ? $company->companyModules
                : $company->companyModules()->withoutGlobalScope('company')->with('module')->get();

            $activePaidSlugs = $entitlements
                ->filter(static fn (CompanyModule $item): bool => $item->isCurrentlyActive() && ! $item->is_trial && $item->module instanceof SaasModule)
                ->map(static fn (CompanyModule $item): string => (string) $item->module->slug)
                ->values()
                ->all();

            $hasAcc = in_array('accounting', $activePaidSlugs, true);
            $hasInv = in_array('inventory', $activePaidSlugs, true);
            $hasPos = in_array('pos', $activePaidSlugs, true);

            if ($hasAcc && $hasInv && $hasPos) {
                return 'elite';
            }

            if ($hasAcc && $hasInv) {
                return 'pro';
            }

            return 'custom_paid';
        }

        if ($company->isOnActiveTrial()) {
            return 'trial';
        }

        return 'starter';
    }

    /**
     * Resolve a concise Indonesian plan tier label for Backoffice company and user tables.
     */
    public function resolveCompanyPlanLabel(Company $company): string
    {
        return match ($this->resolveCompanyPlanTier($company)) {
            'elite' => 'Paket Elite',
            'pro' => 'Paket Pro',
            'custom_paid' => 'Add-On Berbayar',
            'trial' => 'Trial Aktif',
            default => 'Paket Starter',
        };
    }
}
