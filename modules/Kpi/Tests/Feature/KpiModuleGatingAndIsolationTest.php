<?php

declare(strict_types=1);

namespace Modules\Kpi\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Hris\Enums\EmploymentStatus;
use Modules\Hris\Enums\PtkpStatus;
use Modules\Hris\Models\Employee;
use Modules\Kpi\Enums\KpiBonusType;
use Modules\Kpi\Enums\KpiMetricType;
use Modules\Kpi\Enums\KpiPeriodStatus;
use Modules\Kpi\Enums\KpiPeriodType;
use Modules\Kpi\Filament\KpiPlugin;
use Modules\Kpi\Filament\Pages\KpiScorecardDashboardPage;
use Modules\Kpi\Filament\Resources\KpiBonusTierResource;
use Modules\Kpi\Filament\Resources\KpiBonusTierResource\Pages\ListKpiBonusTiers;
use Modules\Kpi\Filament\Resources\KpiEvaluationResource;
use Modules\Kpi\Filament\Resources\KpiEvaluationResource\Pages\ListKpiEvaluations;
use Modules\Kpi\Filament\Resources\KpiIndicatorResource;
use Modules\Kpi\Filament\Resources\KpiIndicatorResource\Pages\ListKpiIndicators;
use Modules\Kpi\Filament\Resources\KpiPeriodResource;
use Modules\Kpi\Filament\Resources\KpiPeriodResource\Pages\ListKpiPeriods;
use Modules\Kpi\Models\KpiBonusTier;
use Modules\Kpi\Models\KpiEvaluation;
use Modules\Kpi\Models\KpiIndicator;
use Modules\Kpi\Models\KpiPeriod;
use Modules\Kpi\Services\KpiEvaluationService;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Models\SaasModule;
use Tests\TestCase;

/**
 * Feature tests verifying KpiPlugin registration, RequiresModule 403 gating, and cross-tenant KPI isolation.
 */
class KpiModuleGatingAndIsolationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure Toko Maju accesses all KPI resources and dashboard while Gym Sehat receives 403 Forbidden.
     */
    public function test_requires_module_grants_toko_maju_and_forbids_gym_sehat_across_all_kpi_routes(): void
    {
        /** Arrange seeded Toko Maju (kpi active) and Gym Sehat (kpi inactive). */
        $this->seed(DatabaseSeeder::class);

        $appPanel = Filament::getPanel('app');
        $this->assertTrue($appPanel->hasPlugin('kpi'));
        $this->assertSame('kpi', KpiPlugin::make()->getId());

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();

        $resourceClasses = [
            KpiIndicatorResource::class,
            KpiBonusTierResource::class,
            KpiPeriodResource::class,
            KpiEvaluationResource::class,
        ];

        /** Act & Assert 1: Toko Maju owner accesses every KPI resource and KpiScorecardDashboardPage. */
        $this->actingAs($owner1);
        Filament::setCurrentPanel($appPanel);
        Filament::setTenant($tokoMaju, isQuiet: true);

        foreach ($resourceClasses as $resourceClass) {
            $this->assertTrue($resourceClass::canAccess());
            $this->get($resourceClass::getUrl('index', ['tenant' => $tokoMaju]))->assertOk();
        }

        $seededEvaluation = KpiEvaluation::query()->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $this->get(KpiEvaluationResource::getUrl('view', ['tenant' => $tokoMaju, 'record' => $seededEvaluation]))->assertOk();

        $this->assertTrue(KpiScorecardDashboardPage::canAccess());
        $this->get(KpiScorecardDashboardPage::getUrl(['tenant' => $tokoMaju]))->assertOk();

        $this->flushSession();

        /** Act & Assert 2: Gym Sehat owner receives 403 Forbidden across all KPI routes. */
        $this->actingAs($owner2);
        Filament::setTenant($gymSehat, isQuiet: true);

        foreach ($resourceClasses as $resourceClass) {
            $this->assertFalse($resourceClass::canAccess());
            $this->get($resourceClass::getUrl('index', ['tenant' => $gymSehat]))->assertForbidden();
        }

        $this->assertFalse(KpiScorecardDashboardPage::canAccess());
        $this->get(KpiScorecardDashboardPage::getUrl(['tenant' => $gymSehat]))->assertForbidden();
    }

    /**
     * Ensure KPI indicators, bonus tiers, periods, and evaluations stay strictly isolated per tenant.
     */
    public function test_kpi_resources_enforce_cross_tenant_isolation_when_both_tenants_have_kpi_active(): void
    {
        /** Arrange seeded Toko Maju and activate kpi on Gym Sehat with its own KPI dataset. */
        $this->seed(DatabaseSeeder::class);

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();

        $kpiModule = SaasModule::query()->where('slug', 'kpi')->firstOrFail();
        app(ActivateCompanyModulesAction::class)->execute($gymSehat, [$kpiModule->getKey()]);

        $gymEmployee = Employee::query()->withoutGlobalScope('company')->create([
            'company_id' => $gymSehat->getKey(),
            'employee_code' => 'GYM-KPI-01',
            'full_name' => 'Trainer Gym KPI',
            'ptkp_status' => PtkpStatus::Tk0,
            'base_salary' => '6000000.0000',
            'employment_status' => EmploymentStatus::Active,
            'join_date' => now()->toDateString(),
        ]);

        $gymBonusTier = KpiBonusTier::query()->withoutGlobalScope('company')->create([
            'company_id' => $gymSehat->getKey(),
            'min_score' => '90.00',
            'max_score' => '120.00',
            'grade' => 'S',
            'bonus_type' => KpiBonusType::FixedAmount,
            'bonus_value' => '1000000.0000',
            'is_active' => true,
        ]);

        $gymIndicator = KpiIndicator::query()->withoutGlobalScope('company')->create([
            'company_id' => $gymSehat->getKey(),
            'code' => 'GYM-IND-01',
            'name' => 'Kepuasan Member Gym',
            'metric_type' => KpiMetricType::ManualPercentage,
            'unit' => '%',
            'default_weight' => '100.00',
            'default_target' => '90.0000',
            'is_active' => true,
        ]);

        $gymPeriod = KpiPeriod::query()->withoutGlobalScope('company')->create([
            'company_id' => $gymSehat->getKey(),
            'name' => 'Periode Gym Sehat',
            'period_type' => KpiPeriodType::Monthly,
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => now()->endOfMonth()->toDateString(),
            'status' => KpiPeriodStatus::Active,
        ]);

        $gymEvaluation = app(KpiEvaluationService::class)->generatePeriodEvaluations($gymPeriod)->firstOrFail();

        $tokoIndicator = KpiIndicator::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $tokoBonusTier = KpiBonusTier::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $tokoPeriod = KpiPeriod::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $tokoEvaluation = KpiEvaluation::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();

        /** Assert Toko Maju sees only Toko Maju records and gets 404 for Gym Sehat URLs. */
        $this->actingAs($owner1);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        Livewire::test(ListKpiIndicators::class)
            ->assertCanSeeTableRecords([$tokoIndicator])
            ->assertCanNotSeeTableRecords([$gymIndicator]);

        Livewire::test(ListKpiBonusTiers::class)
            ->assertCanSeeTableRecords([$tokoBonusTier])
            ->assertCanNotSeeTableRecords([$gymBonusTier]);

        Livewire::test(ListKpiPeriods::class)
            ->assertCanSeeTableRecords([$tokoPeriod])
            ->assertCanNotSeeTableRecords([$gymPeriod]);

        Livewire::test(ListKpiEvaluations::class)
            ->assertCanSeeTableRecords([$tokoEvaluation])
            ->assertCanNotSeeTableRecords([$gymEvaluation]);

        $this->get('/app/'.$tokoMaju->slug.'/kpi-indicators/'.$gymIndicator->getKey().'/edit')->assertNotFound();
        $this->get('/app/'.$tokoMaju->slug.'/kpi-periods/'.$gymPeriod->getKey().'/edit')->assertNotFound();
        $this->get('/app/'.$tokoMaju->slug.'/kpi-evaluations/'.$gymEvaluation->getKey())->assertNotFound();

        $this->flushSession();

        /** Assert Gym Sehat sees only Gym Sehat records. */
        $this->actingAs($owner2);
        Filament::setTenant($gymSehat, isQuiet: true);

        Livewire::test(ListKpiIndicators::class)
            ->assertCanSeeTableRecords([$gymIndicator])
            ->assertCanNotSeeTableRecords([$tokoIndicator]);

        Livewire::test(ListKpiPeriods::class)
            ->assertCanSeeTableRecords([$gymPeriod])
            ->assertCanNotSeeTableRecords([$tokoPeriod]);

        Livewire::test(ListKpiEvaluations::class)
            ->assertCanSeeTableRecords([$gymEvaluation])
            ->assertCanNotSeeTableRecords([$tokoEvaluation]);

        $this->assertSame($gymEmployee->getKey(), $gymEvaluation->employee_id);
    }
}

