<?php

declare(strict_types=1);

namespace Modules\Kpi\Database\Seeders;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Seeder;
use Modules\Hris\Models\Employee;
use Modules\Kpi\Enums\KpiBonusType;
use Modules\Kpi\Enums\KpiEvaluationStatus;
use Modules\Kpi\Enums\KpiMetricType;
use Modules\Kpi\Enums\KpiPeriodStatus;
use Modules\Kpi\Enums\KpiPeriodType;
use Modules\Kpi\Models\KpiBonusTier;
use Modules\Kpi\Models\KpiEvaluation;
use Modules\Kpi\Models\KpiEvaluationItem;
use Modules\Kpi\Models\KpiIndicator;
use Modules\Kpi\Models\KpiPeriod;
use Modules\Kpi\Services\KpiEvaluationService;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Models\Order;

/**
 * Idempotently seeds KPI bonus tiers, 100%-weight indicators, active periods, and evaluations only for KPI-enabled tenants.
 */
class KpiDemoSeeder extends Seeder
{
    /**
     * Run the database seeds strictly in local and testing environments.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $evaluationService = app(KpiEvaluationService::class);
        $companies = Company::query()->orderBy('id')->get();

        foreach ($companies as $company) {
            if (! $company->hasActiveModule('kpi')) {
                continue;
            }

            $this->seedCompanyKpi($company, $evaluationService);
        }
    }

    /**
     * Seed KPI tiers, indicators, active period (12-week for PT Sinergi Karya, monthly for others), and employee evaluations.
     */
    private function seedCompanyKpi(Company $company, KpiEvaluationService $evaluationService): void
    {
        $companyId = (int) $company->getKey();

        $this->seedBonusTiers($companyId);
        $this->seedIndicators($companyId);

        $empOne = Employee::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('employee_code', 'EMP-001')
            ->first();

        if ($empOne instanceof Employee) {
            Order::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('payment_status', PaymentStatus::Paid->value)
                ->whereNull('salesperson_employee_id')
                ->update(['salesperson_employee_id' => $empOne->getKey()]);
        }

        $now = now();
        $periodMonth = (int) $now->month;
        $periodYear = (int) $now->year;

        $isTwelveWeekTenant = $company->slug === 'sinergi-karya';
        $periodType = $isTwelveWeekTenant ? KpiPeriodType::TwelveWeek : KpiPeriodType::Monthly;
        $startDate = $now->copy()->startOfMonth();
        $endDate = $isTwelveWeekTenant
            ? $startDate->copy()->addWeeks(12)->subDay()
            : $now->copy()->endOfMonth();
        $periodName = $isTwelveWeekTenant
            ? sprintf('Evaluasi KPI 12-Week Sprint Q%d %d', (int) ceil($periodMonth / 3), $periodYear)
            : sprintf('Evaluasi KPI %s', $now->format('F Y'));

        $period = KpiPeriod::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                [
                    'company_id' => $companyId,
                    'period_type' => $periodType->value,
                    'payroll_period_year' => $periodYear,
                    'payroll_period_month' => $periodMonth,
                ],
                [
                    'name' => $periodName,
                    'start_date' => $startDate->toDateString(),
                    'end_date' => $endDate->toDateString(),
                    'status' => KpiPeriodStatus::Active,
                    'notes' => "Periode KPI aktif untuk {$company->name} yang terhubung ke Payroll.",
                ],
            );

        $evaluationService->generatePeriodEvaluations($period);

        if (! $empOne instanceof Employee) {
            return;
        }

        $empOneEvaluation = KpiEvaluation::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('kpi_period_id', $period->getKey())
            ->where('employee_id', $empOne->getKey())
            ->first();

        if (! $empOneEvaluation instanceof KpiEvaluation || $empOneEvaluation->status !== KpiEvaluationStatus::Draft) {
            return;
        }

        $manualItem = KpiEvaluationItem::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('kpi_evaluation_id', $empOneEvaluation->getKey())
            ->where('metric_type_snapshot', KpiMetricType::ManualPercentage->value)
            ->first();

        if ($manualItem instanceof KpiEvaluationItem) {
            $manualItem->update([
                'actual_value' => '90.0000',
                'notes' => 'Penilaian kualitas layanan pelanggan & kedisiplinan oleh supervisor.',
            ]);
        }

        $recalculated = $evaluationService->syncAndRecalculate($empOneEvaluation);

        /** Resolve the company's owner user as evaluator/approver for clean multi-tenant isolation. */
        $approver = $company->users()->orderBy('users.id')->first();

        if ($approver instanceof User) {
            $evaluationService->approveEvaluation($recalculated, $approver);
        }
    }

    /**
     * Seed the four standard KPI grade bonus tiers for the demo tenant.
     */
    private function seedBonusTiers(int $companyId): void
    {
        $tiers = [
            [
                'grade' => 'A',
                'min_score' => '95.00',
                'max_score' => '999.99',
                'bonus_type' => KpiBonusType::PercentageOfBaseSalary,
                'bonus_value' => '15.0000',
            ],
            [
                'grade' => 'B',
                'min_score' => '85.00',
                'max_score' => '94.99',
                'bonus_type' => KpiBonusType::PercentageOfBaseSalary,
                'bonus_value' => '10.0000',
            ],
            [
                'grade' => 'C',
                'min_score' => '75.00',
                'max_score' => '84.99',
                'bonus_type' => KpiBonusType::PercentageOfBaseSalary,
                'bonus_value' => '5.0000',
            ],
            [
                'grade' => 'D',
                'min_score' => '0.00',
                'max_score' => '74.99',
                'bonus_type' => KpiBonusType::FixedAmount,
                'bonus_value' => '0.0000',
            ],
        ];

        foreach ($tiers as $tier) {
            KpiBonusTier::query()
                ->withoutGlobalScope('company')
                ->updateOrCreate(
                    [
                        'company_id' => $companyId,
                        'grade' => $tier['grade'],
                    ],
                    [
                        'min_score' => $tier['min_score'],
                        'max_score' => $tier['max_score'],
                        'bonus_type' => $tier['bonus_type'],
                        'bonus_value' => $tier['bonus_value'],
                        'is_active' => true,
                    ],
                );
        }
    }

    /**
     * Seed the four balanced KPI indicators totaling 100.00% weight for the company.
     */
    private function seedIndicators(int $companyId): void
    {
        $indicators = [
            [
                'code' => 'KPI-SLS-01',
                'name' => 'Target Omzet Penjualan',
                'description' => 'Total omzet pesanan lunas yang ditangani karyawan dalam periode evaluasi.',
                'metric_type' => KpiMetricType::SalesRevenue,
                'unit' => 'IDR',
                'default_weight' => '40.00',
                'default_target' => '150000.0000',
            ],
            [
                'code' => 'KPI-ATT-01',
                'name' => 'Tingkat Kehadiran',
                'description' => 'Persentase kehadiran kerja dari total hari absensi tercatat.',
                'metric_type' => KpiMetricType::AttendanceRate,
                'unit' => '%',
                'default_weight' => '25.00',
                'default_target' => '95.0000',
            ],
            [
                'code' => 'KPI-PNC-01',
                'name' => 'Ketepatan Waktu',
                'description' => 'Persentase kehadiran tepat waktu tanpa keterlambatan.',
                'metric_type' => KpiMetricType::PunctualityRate,
                'unit' => '%',
                'default_weight' => '20.00',
                'default_target' => '90.0000',
            ],
            [
                'code' => 'KPI-SVC-01',
                'name' => 'Kualitas Layanan & Eksekusi',
                'description' => 'Penilaian kualitatif pelayanan dan ketuntasan tugas oleh atasan langsung.',
                'metric_type' => KpiMetricType::ManualPercentage,
                'unit' => '%',
                'default_weight' => '15.00',
                'default_target' => '90.0000',
            ],
        ];

        foreach ($indicators as $indicator) {
            KpiIndicator::query()
                ->withoutGlobalScope('company')
                ->updateOrCreate(
                    [
                        'company_id' => $companyId,
                        'code' => $indicator['code'],
                    ],
                    [
                        'department_id' => null,
                        'position_id' => null,
                        'name' => $indicator['name'],
                        'description' => $indicator['description'],
                        'metric_type' => $indicator['metric_type'],
                        'unit' => $indicator['unit'],
                        'default_weight' => $indicator['default_weight'],
                        'default_target' => $indicator['default_target'],
                        'is_higher_better' => true,
                        'is_active' => true,
                    ],
                );
        }
    }
}
