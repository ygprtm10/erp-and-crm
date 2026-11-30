<?php

declare(strict_types=1);

namespace Modules\Kpi\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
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
use Tests\TestCase;

/**
 * Feature tests verifying KpiPlugin registration, RequiresModule 403 gating, and cross-tenant KPI isolation.
 */
class KpiModuleGatingAndIsolationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure PT Sinergi Karya accesses all KPI resources while Toko Maju and Gym Sehat receive 403 Forbidden.
     */
    public function test_requires_module_grants_sinergi_karya_and_forbids_toko_maju_and_gym_sehat(): void
    {
        /** Arrange seeded PT Sinergi Karya (kpi active) and Toko Maju / Gym Sehat (kpi inactive). */
        $this->seed(DatabaseSeeder::class);

        $appPanel = Filament::getPanel('app');
        $this->assertTrue($appPanel->hasPlugin('kpi'));
        $this->assertSame('kpi', KpiPlugin::make()->getId());

        $officeOwner = User::query()->where('email', 'office@test.com')->firstOrFail();
        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();
        $sinergiKarya = Company::query()->where('slug', 'sinergi-karya')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();

        $resourceClasses = [
            KpiIndicatorResource::class,
            KpiBonusTierResource::class,
            KpiPeriodResource::class,
            KpiEvaluationResource::class,
        ];

        /** Act & Assert 1: PT Sinergi Karya owner accesses every KPI resource and KpiScorecardDashboardPage. */
        $this->actingAs($officeOwner);
        Filament::setCurrentPanel($appPanel);
        Filament::setTenant($sinergiKarya, isQuiet: true);

        foreach ($resourceClasses as $resourceClass) {
            $this->assertTrue($resourceClass::canAccess());
            $this->get($resourceClass::getUrl('index', ['tenant' => $sinergiKarya]))->assertOk();
        }

        $seededEvaluation = KpiEvaluation::query()->where('company_id', $sinergiKarya->getKey())->firstOrFail();
        $this->get(KpiEvaluationResource::getUrl('view', ['tenant' => $sinergiKarya, 'record' => $seededEvaluation]))->assertOk();

        $this->assertTrue(KpiScorecardDashboardPage::canAccess());
        $this->get(KpiScorecardDashboardPage::getUrl(['tenant' => $sinergiKarya]))->assertOk();

        $this->flushSession();

        /** Act & Assert 2: Toko Maju and Gym Sehat owners receive 403 Forbidden across all KPI routes. */
        foreach ([[$owner1, $tokoMaju], [$owner2, $gymSehat]] as [$deniedUser, $deniedCompany]) {
            $this->actingAs($deniedUser);
            Filament::setTenant($deniedCompany, isQuiet: true);

            foreach ($resourceClasses as $resourceClass) {
                $this->assertFalse($resourceClass::canAccess());
                $this->get($resourceClass::getUrl('index', ['tenant' => $deniedCompany]))->assertForbidden();
            }

            $this->assertFalse(KpiScorecardDashboardPage::canAccess());
            $this->get(KpiScorecardDashboardPage::getUrl(['tenant' => $deniedCompany]))->assertForbidden();

            $this->flushSession();
        }
    }

    /**
     * Ensure KPI indicators, bonus tiers, periods, and evaluations stay strictly isolated per tenant.
     */
    public function test_kpi_resources_enforce_cross_tenant_isolation_between_active_kpi_tenants(): void
    {
        /** Arrange seeded PT Sinergi Karya and Gaya Studio (both with active KPI and independent datasets). */
        $this->seed(DatabaseSeeder::class);

        $officeOwner = User::query()->where('email', 'office@test.com')->firstOrFail();
        $salonOwner = User::query()->where('email', 'salon@test.com')->firstOrFail();
        $sinergiKarya = Company::query()->where('slug', 'sinergi-karya')->firstOrFail();
        $gayaStudio = Company::query()->where('slug', 'gaya-studio')->firstOrFail();

        $sinergiIndicator = KpiIndicator::query()->withoutGlobalScope('company')->where('company_id', $sinergiKarya->getKey())->firstOrFail();
        $sinergiBonusTier = KpiBonusTier::query()->withoutGlobalScope('company')->where('company_id', $sinergiKarya->getKey())->firstOrFail();
        $sinergiPeriod = KpiPeriod::query()->withoutGlobalScope('company')->where('company_id', $sinergiKarya->getKey())->firstOrFail();
        $sinergiEvaluation = KpiEvaluation::query()->withoutGlobalScope('company')->where('company_id', $sinergiKarya->getKey())->firstOrFail();

        $salonIndicator = KpiIndicator::query()->withoutGlobalScope('company')->where('company_id', $gayaStudio->getKey())->firstOrFail();
        $salonBonusTier = KpiBonusTier::query()->withoutGlobalScope('company')->where('company_id', $gayaStudio->getKey())->firstOrFail();
        $salonPeriod = KpiPeriod::query()->withoutGlobalScope('company')->where('company_id', $gayaStudio->getKey())->firstOrFail();
        $salonEvaluation = KpiEvaluation::query()->withoutGlobalScope('company')->where('company_id', $gayaStudio->getKey())->firstOrFail();

        /** Assert PT Sinergi Karya sees only its own records and gets 404 for Gaya Studio URLs. */
        $this->actingAs($officeOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($sinergiKarya, isQuiet: true);

        Livewire::test(ListKpiIndicators::class)
            ->assertCanSeeTableRecords([$sinergiIndicator])
            ->assertCanNotSeeTableRecords([$salonIndicator]);

        Livewire::test(ListKpiBonusTiers::class)
            ->assertCanSeeTableRecords([$sinergiBonusTier])
            ->assertCanNotSeeTableRecords([$salonBonusTier]);

        Livewire::test(ListKpiPeriods::class)
            ->assertCanSeeTableRecords([$sinergiPeriod])
            ->assertCanNotSeeTableRecords([$salonPeriod]);

        Livewire::test(ListKpiEvaluations::class)
            ->assertCanSeeTableRecords([$sinergiEvaluation])
            ->assertCanNotSeeTableRecords([$salonEvaluation]);

        $this->get('/app/'.$sinergiKarya->slug.'/kpi-indicators/'.$salonIndicator->getKey().'/edit')->assertNotFound();
        $this->get('/app/'.$sinergiKarya->slug.'/kpi-periods/'.$salonPeriod->getKey().'/edit')->assertNotFound();
        $this->get('/app/'.$sinergiKarya->slug.'/kpi-evaluations/'.$salonEvaluation->getKey())->assertNotFound();

        $this->flushSession();

        /** Assert Gaya Studio sees only Gaya Studio records. */
        $this->actingAs($salonOwner);
        Filament::setTenant($gayaStudio, isQuiet: true);

        Livewire::test(ListKpiIndicators::class)
            ->assertCanSeeTableRecords([$salonIndicator])
            ->assertCanNotSeeTableRecords([$sinergiIndicator]);

        Livewire::test(ListKpiPeriods::class)
            ->assertCanSeeTableRecords([$salonPeriod])
            ->assertCanNotSeeTableRecords([$sinergiPeriod]);

        Livewire::test(ListKpiEvaluations::class)
            ->assertCanSeeTableRecords([$salonEvaluation])
            ->assertCanNotSeeTableRecords([$sinergiEvaluation]);
    }
}
