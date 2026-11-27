<?php

declare(strict_types=1);

namespace Modules\Kpi\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Core\Models\Branch;
use Modules\Hris\Models\Employee;
use Modules\Kpi\Enums\KpiEvaluationStatus;
use Modules\Kpi\Enums\KpiMetricType;
use Modules\Kpi\Enums\KpiPeriodStatus;
use Modules\Kpi\Enums\KpiPeriodType;
use Modules\Kpi\Filament\Pages\KpiScorecardDashboardPage;
use Modules\Kpi\Filament\Resources\KpiEvaluationResource;
use Modules\Kpi\Filament\Resources\KpiEvaluationResource\Pages\ViewKpiEvaluation;
use Modules\Kpi\Filament\Resources\KpiEvaluationResource\RelationManagers\EvaluationItemsRelationManager;
use Modules\Kpi\Filament\Resources\KpiPeriodResource\Pages\ListKpiPeriods;
use Modules\Kpi\Models\KpiEvaluation;
use Modules\Kpi\Models\KpiEvaluationItem;
use Modules\Kpi\Models\KpiPeriod;
use Modules\Kpi\Services\KpiEvaluationService;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Models\Order;
use Tests\TestCase;

/**
 * Feature tests verifying Filament KPI period generation, sync, approval, locking, and scorecard dashboard.
 */
class KpiFilamentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure KpiPeriodResource table actions activate, generate employee evaluations, and close a period.
     */
    public function test_kpi_period_resource_generates_evaluations_and_transitions_status(): void
    {
        /** Arrange seeded Toko Maju and a fresh draft KPI period for next month. */
        $this->seed(DatabaseSeeder::class);

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $nextMonth = now()->addMonth();

        $draftPeriod = KpiPeriod::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'name' => sprintf('Evaluasi KPI %s', $nextMonth->format('F Y')),
            'period_type' => KpiPeriodType::Monthly,
            'start_date' => $nextMonth->copy()->startOfMonth()->toDateString(),
            'end_date' => $nextMonth->copy()->endOfMonth()->toDateString(),
            'status' => KpiPeriodStatus::Draft,
            'payroll_period_month' => (int) $nextMonth->month,
            'payroll_period_year' => (int) $nextMonth->year,
        ]);

        $this->actingAs($owner1);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        /** Act 1: Activate the draft period via Table Action. */
        Livewire::test(ListKpiPeriods::class)
            ->callAction(TestAction::make('activatePeriod')->table($draftPeriod))
            ->assertHasNoActionErrors();

        $this->assertSame(KpiPeriodStatus::Active, $draftPeriod->refresh()->status);

        /** Act 2: Generate employee evaluations via Table Action. */
        Livewire::test(ListKpiPeriods::class)
            ->callAction(TestAction::make('generateEvaluations')->table($draftPeriod))
            ->assertHasNoActionErrors()
            ->assertNotified('2 evaluasi karyawan berhasil dibuat/disinkronkan.');

        $generatedEvaluations = KpiEvaluation::query()
            ->where('kpi_period_id', $draftPeriod->getKey())
            ->get();

        $this->assertCount(2, $generatedEvaluations);
        $this->assertTrue($generatedEvaluations->every(static fn (KpiEvaluation $eval): bool => $eval->status === KpiEvaluationStatus::Draft));

        /** Act 3: Close the active period via Table Action. */
        Livewire::test(ListKpiPeriods::class)
            ->callAction(TestAction::make('closePeriod')->table($draftPeriod))
            ->assertHasNoActionErrors();

        $this->assertSame(KpiPeriodStatus::Closed, $draftPeriod->refresh()->status);
    }

    /**
     * Ensure KpiEvaluationResource syncs auto metrics, updates manual items, validates 100% weight, approves, and locks.
     */
    public function test_kpi_evaluation_sync_item_edit_weight_validation_approve_and_lock_workflow(): void
    {
        /** Arrange seeded Toko Maju, EMP-001, and a fresh generated draft evaluation for next month. */
        $this->seed(DatabaseSeeder::class);

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $empOne = Employee::query()->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('employee_code', 'EMP-001')
            ->firstOrFail();

        $nextMonth = now()->addMonth();
        $period = KpiPeriod::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'name' => 'Periode Workflow Uji',
            'period_type' => KpiPeriodType::Monthly,
            'start_date' => $nextMonth->copy()->startOfMonth()->toDateString(),
            'end_date' => $nextMonth->copy()->endOfMonth()->toDateString(),
            'status' => KpiPeriodStatus::Active,
        ]);

        app(KpiEvaluationService::class)->generatePeriodEvaluations($period);

        $evaluation = KpiEvaluation::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('kpi_period_id', $period->getKey())
            ->where('employee_id', $empOne->getKey())
            ->firstOrFail();

        $this->actingAs($owner1);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        /** Act 1: Edit manual KPI item in RelationManager and verify automatic recalculation. */
        $manualItem = KpiEvaluationItem::query()
            ->where('kpi_evaluation_id', $evaluation->getKey())
            ->where('metric_type_snapshot', KpiMetricType::ManualPercentage->value)
            ->firstOrFail();

        Livewire::test(EvaluationItemsRelationManager::class, [
            'ownerRecord' => $evaluation,
            'pageClass' => ViewKpiEvaluation::class,
        ])
            ->callAction(TestAction::make('edit')->table($manualItem), data: [
                'weight' => '15.00',
                'target_value' => '90.0000',
                'actual_value' => '90.0000',
                'notes' => 'Pelayanan prima',
            ])
            ->assertHasNoActionErrors();

        $manualItem->refresh();
        $evaluation->refresh();

        $this->assertSame('100.00', $manualItem->achievement_percentage);
        $this->assertSame('15.00', $manualItem->weighted_score);
        $this->assertSame('15.00', $evaluation->final_score);

        /** Act 2: Record a paid sales order in the period and run "Sinkronkan Data Otomatis" on ViewKpiEvaluation. */
        $order = new Order([
            'company_id' => $tokoMaju->getKey(),
            'branch_id' => $branch->getKey(),
            'salesperson_employee_id' => $empOne->getKey(),
            'order_number' => 'TRX-KPI-SYNC-01',
            'channel' => OrderChannel::Pos,
            'order_status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
            'subtotal' => '150000.0000',
            'discount_total' => '0.0000',
            'tax_total' => '0.0000',
            'grand_total' => '150000.0000',
        ]);
        $order->created_at = $nextMonth->copy()->startOfMonth()->addDays(2);
        $order->updated_at = $order->created_at;
        $order->save();

        Livewire::test(ViewKpiEvaluation::class, ['record' => $evaluation->getKey()])
            ->callAction('syncMetrics')
            ->assertHasNoActionErrors();

        $salesItem = KpiEvaluationItem::query()
            ->where('kpi_evaluation_id', $evaluation->getKey())
            ->where('metric_type_snapshot', KpiMetricType::SalesRevenue->value)
            ->firstOrFail();

        $evaluation->refresh();
        $this->assertSame('150000.0000', $salesItem->actual_value);
        $this->assertSame('40.00', $salesItem->weighted_score);
        $this->assertSame('55.00', $evaluation->final_score);

        /** Act 3: Verify approval rejects when total_weight != 100.00% and notifies clearly. */
        Livewire::test(EvaluationItemsRelationManager::class, [
            'ownerRecord' => $evaluation,
            'pageClass' => ViewKpiEvaluation::class,
        ])
            ->callAction(TestAction::make('edit')->table($manualItem), data: [
                'weight' => '10.00',
                'target_value' => '90.0000',
                'actual_value' => '90.0000',
            ])
            ->assertHasNoActionErrors();

        Livewire::test(ViewKpiEvaluation::class, ['record' => $evaluation->getKey()])
            ->callAction('approveEvaluation')
            ->assertNotified('Persetujuan KPI ditolak');

        $this->assertSame(KpiEvaluationStatus::Draft, $evaluation->refresh()->status);

        /** Restore weight to 15.00% and raise manual achievement to 120% (actual 108/90) + adjust attendance/punctuality for Grade B/A. */
        Livewire::test(EvaluationItemsRelationManager::class, [
            'ownerRecord' => $evaluation,
            'pageClass' => ViewKpiEvaluation::class,
        ])
            ->callAction(TestAction::make('edit')->table($manualItem), data: [
                'weight' => '15.00',
                'target_value' => '90.0000',
                'actual_value' => '90.0000',
            ])
            ->assertHasNoActionErrors();

        /** Boost sales order so sales reaches 120% cap (48.00) and raise manual weight/score via sales + attendance check, or set bonus tier D/C. */
        $order->update(['grand_total' => '180000.0000']);

        Livewire::test(ViewKpiEvaluation::class, ['record' => $evaluation->getKey()])
            ->callAction('syncMetrics')
            ->assertHasNoActionErrors();

        /** Adjust manual item weight to 30% + attendance weight to 5% + punctuality 25% -> wait, keep 40+25+20+15=100; give EMP-001 100% score via target override on attendance/punctuality? Actually sales 120%*40%=48 + manual 100%*15%=15 => 63.00 (Grade D = 0 bonus). Let's set manual target to 50 so 90/50=120% (18.00) and sales weight 60% -> 40/60. Simpler: let's update order to 300000 and set manual weight 60%, attendance 0%, punctuality 0%, sales 40% -> 48 + 72 = 120% (Grade A)! */
        $attendanceItem = KpiEvaluationItem::query()
            ->where('kpi_evaluation_id', $evaluation->getKey())
            ->where('metric_type_snapshot', KpiMetricType::AttendanceRate->value)
            ->firstOrFail();
        $punctualityItem = KpiEvaluationItem::query()
            ->where('kpi_evaluation_id', $evaluation->getKey())
            ->where('metric_type_snapshot', KpiMetricType::PunctualityRate->value)
            ->firstOrFail();

        $attendanceItem->update(['weight' => '0.00']);
        $punctualityItem->update(['weight' => '0.00']);

        Livewire::test(EvaluationItemsRelationManager::class, [
            'ownerRecord' => $evaluation,
            'pageClass' => ViewKpiEvaluation::class,
        ])
            ->callAction(TestAction::make('edit')->table($manualItem), data: [
                'weight' => '60.00',
                'target_value' => '100.0000',
                'actual_value' => '100.0000',
            ])
            ->assertHasNoActionErrors();

        /** Now total_weight = 40 + 60 = 100.00%, final_score = 48.00 + 60.00 = 108.00 (Grade A = 15% of base_salary). */
        $evaluation->refresh();
        $this->assertSame('100.00', $evaluation->total_weight);
        $this->assertSame('108.00', $evaluation->final_score);
        $this->assertSame('A', $evaluation->grade);

        $expectedBonus = bcmul((string) $empOne->base_salary, '0.15', 4);
        $this->assertSame($expectedBonus, $evaluation->bonus_amount);

        /** Act 4: Submit, approve, and lock evaluation via ViewKpiEvaluation header actions. */
        Livewire::test(ViewKpiEvaluation::class, ['record' => $evaluation->getKey()])
            ->callAction('submitEvaluation')
            ->assertHasNoActionErrors();

        $this->assertSame(KpiEvaluationStatus::Submitted, $evaluation->refresh()->status);

        Livewire::test(ViewKpiEvaluation::class, ['record' => $evaluation->getKey()])
            ->callAction('approveEvaluation')
            ->assertHasNoActionErrors();

        $evaluation->refresh();
        $this->assertSame(KpiEvaluationStatus::Approved, $evaluation->status);
        $this->assertSame($owner1->getKey(), $evaluation->approved_by);
        $this->assertSame($expectedBonus, $evaluation->bonus_amount);

        Livewire::test(ViewKpiEvaluation::class, ['record' => $evaluation->getKey()])
            ->callAction('lockEvaluation')
            ->assertHasNoActionErrors();

        $evaluation->refresh();
        $this->assertSame(KpiEvaluationStatus::Locked, $evaluation->status);
        $this->assertFalse(KpiEvaluationResource::canEdit($evaluation));

        $relationComponent = Livewire::test(EvaluationItemsRelationManager::class, [
            'ownerRecord' => $evaluation,
            'pageClass' => ViewKpiEvaluation::class,
        ]);
        $this->assertTrue($relationComponent->instance()->isReadOnly());
    }

    /**
     * Ensure KpiScorecardDashboardPage displays summary metrics and reacts to period filter changes.
     */
    public function test_kpi_scorecard_dashboard_page_displays_metrics_and_filters_by_period(): void
    {
        /** Arrange seeded Toko Maju and a second KPI period with no evaluations yet. */
        $this->seed(DatabaseSeeder::class);

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $seededPeriod = KpiPeriod::query()->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->firstOrFail();

        $emptyPeriod = KpiPeriod::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'name' => 'Periode Kosong Q4',
            'period_type' => KpiPeriodType::Quarterly,
            'start_date' => now()->addMonths(2)->startOfMonth()->toDateString(),
            'end_date' => now()->addMonths(4)->endOfMonth()->toDateString(),
            'status' => KpiPeriodStatus::Draft,
        ]);

        $this->actingAs($owner1);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        /** Act 1: Render default active period scorecard on KpiScorecardDashboardPage. */
        $component = Livewire::test(KpiScorecardDashboardPage::class)
            ->assertOk()
            ->assertSee($seededPeriod->name)
            ->assertSee('Rina Wijaya')
            ->assertSee('Total Karyawan Dinilai')
            ->assertSee('Total Estimasi Bonus KPI');

        $this->assertSame(2, $component->instance()->scorecardData['total_evaluated']);

        /** Act 2: Switch period filter to emptyPeriod and verify metrics update cleanly. */
        $component
            ->fillForm(['kpi_period_id' => $emptyPeriod->getKey()])
            ->call('refreshScorecard')
            ->assertSee('Periode Kosong Q4');

        $this->assertSame(0, $component->instance()->scorecardData['total_evaluated']);
        $this->assertSame('0.00', $component->instance()->scorecardData['average_score']);
    }
}

