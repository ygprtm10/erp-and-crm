<?php

declare(strict_types=1);

namespace Modules\Hris\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Hris\Filament\HrisPlugin;
use Modules\Hris\Filament\Resources\AttendanceResource;
use Modules\Hris\Filament\Resources\AttendanceResource\Pages\ListAttendances;
use Modules\Hris\Filament\Resources\DepartmentResource;
use Modules\Hris\Filament\Resources\EmployeeResource;
use Modules\Hris\Filament\Resources\EmployeeResource\Pages\ListEmployees;
use Modules\Hris\Filament\Resources\LeaveRequestResource;
use Modules\Hris\Filament\Resources\LeaveRequestResource\Pages\ListLeaveRequests;
use Modules\Hris\Filament\Resources\PayrollRunResource;
use Modules\Hris\Filament\Resources\PayrollRunResource\Pages\ListPayrollRuns;
use Modules\Hris\Filament\Resources\PositionResource;
use Modules\Hris\Filament\Resources\WorkShiftResource;
use Modules\Hris\Models\Attendance;
use Modules\Hris\Models\Employee;
use Modules\Hris\Models\LeaveRequest;
use Modules\Hris\Models\PayrollRun;
use Modules\Platform\Filament\Tenant\Pages\CompanySettingsPage;
use Tests\TestCase;

/**
 * Feature tests verifying HrisPlugin registration, RequiresModule 403 gating, and cross-tenant HRIS isolation.
 */
class HrisModuleGatingAndIsolationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure PT Sinergi Karya accesses all HRIS resources while Toko Maju and Gym Sehat receive 403 Forbidden.
     */
    public function test_requires_module_grants_sinergi_karya_and_forbids_toko_maju_and_gym_sehat(): void
    {
        /** Arrange seeded PT Sinergi Karya (hris active) and Toko Maju / Gym Sehat (hris inactive). */
        $this->seed(DatabaseSeeder::class);

        $appPanel = Filament::getPanel('app');
        $this->assertTrue($appPanel->hasPlugin('hris'));
        $this->assertSame('hris', HrisPlugin::make()->getId());

        $officeOwner = User::query()->where('email', 'office@test.com')->firstOrFail();
        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();
        $sinergiKarya = Company::query()->where('slug', 'sinergi-karya')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();

        $resourceClasses = [
            DepartmentResource::class,
            PositionResource::class,
            WorkShiftResource::class,
            EmployeeResource::class,
            AttendanceResource::class,
            LeaveRequestResource::class,
            PayrollRunResource::class,
        ];

        /** Act & Assert 1: PT Sinergi Karya owner accesses every HRIS resource and sees payroll defaults in settings. */
        $this->actingAs($officeOwner);
        Filament::setCurrentPanel($appPanel);
        Filament::setTenant($sinergiKarya, isQuiet: true);

        foreach ($resourceClasses as $resourceClass) {
            $this->assertTrue($resourceClass::canAccess());
            $this->get($resourceClass::getUrl('index', ['tenant' => $sinergiKarya]))->assertOk();
        }

        $seededRun = PayrollRun::query()->where('company_id', $sinergiKarya->getKey())->firstOrFail();
        $this->get(PayrollRunResource::getUrl('view', ['tenant' => $sinergiKarya, 'record' => $seededRun]))->assertOk();

        $this->get(CompanySettingsPage::getUrl(['tenant' => $sinergiKarya]))
            ->assertOk()
            ->assertSee('Pengaturan Default Payroll (PPh 21 &amp; BPJS)', false);

        $this->flushSession();

        /** Act & Assert 2: Toko Maju and Gym Sehat owners receive 403 Forbidden on all HRIS routes. */
        foreach ([[$owner1, $tokoMaju], [$owner2, $gymSehat]] as [$deniedUser, $deniedCompany]) {
            $this->actingAs($deniedUser);
            Filament::setTenant($deniedCompany, isQuiet: true);

            foreach ($resourceClasses as $resourceClass) {
                $this->assertFalse($resourceClass::canAccess());
                $this->get($resourceClass::getUrl('index', ['tenant' => $deniedCompany]))->assertForbidden();
            }

            $this->get(CompanySettingsPage::getUrl(['tenant' => $deniedCompany]))
                ->assertOk()
                ->assertDontSee('Pengaturan Default Payroll (PPh 21 &amp; BPJS)', false);

            $this->flushSession();
        }
    }

    /**
     * Ensure HRIS employees, attendances, leave requests, and payroll runs stay strictly isolated per tenant.
     */
    public function test_hris_resources_enforce_cross_tenant_isolation_between_active_hris_tenants(): void
    {
        /** Arrange seeded PT Sinergi Karya and Gaya Studio (both with active HRIS and independent records). */
        $this->seed(DatabaseSeeder::class);

        $officeOwner = User::query()->where('email', 'office@test.com')->firstOrFail();
        $salonOwner = User::query()->where('email', 'salon@test.com')->firstOrFail();
        $sinergiKarya = Company::query()->where('slug', 'sinergi-karya')->firstOrFail();
        $gayaStudio = Company::query()->where('slug', 'gaya-studio')->firstOrFail();

        $sinergiEmployee = Employee::query()->withoutGlobalScope('company')->where('company_id', $sinergiKarya->getKey())->firstOrFail();
        $sinergiAttendance = Attendance::query()->withoutGlobalScope('company')->where('company_id', $sinergiKarya->getKey())->firstOrFail();
        $sinergiLeave = LeaveRequest::query()->withoutGlobalScope('company')->where('company_id', $sinergiKarya->getKey())->firstOrFail();
        $sinergiPayrollRun = PayrollRun::query()->withoutGlobalScope('company')->where('company_id', $sinergiKarya->getKey())->firstOrFail();

        $salonEmployee = Employee::query()->withoutGlobalScope('company')->where('company_id', $gayaStudio->getKey())->firstOrFail();
        $salonAttendance = Attendance::query()->withoutGlobalScope('company')->where('company_id', $gayaStudio->getKey())->firstOrFail();
        $salonLeave = LeaveRequest::query()->withoutGlobalScope('company')->where('company_id', $gayaStudio->getKey())->firstOrFail();
        $salonPayrollRun = PayrollRun::query()->withoutGlobalScope('company')->where('company_id', $gayaStudio->getKey())->firstOrFail();

        /** Assert PT Sinergi Karya sees only its own records and gets 404 for Gaya Studio employee/payroll URLs. */
        $this->actingAs($officeOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($sinergiKarya, isQuiet: true);

        Livewire::test(ListEmployees::class)
            ->assertCanSeeTableRecords([$sinergiEmployee])
            ->assertCanNotSeeTableRecords([$salonEmployee]);

        Livewire::test(ListAttendances::class)
            ->assertCanSeeTableRecords([$sinergiAttendance])
            ->assertCanNotSeeTableRecords([$salonAttendance]);

        Livewire::test(ListLeaveRequests::class)
            ->assertCanSeeTableRecords([$sinergiLeave])
            ->assertCanNotSeeTableRecords([$salonLeave]);

        Livewire::test(ListPayrollRuns::class)
            ->assertCanSeeTableRecords([$sinergiPayrollRun])
            ->assertCanNotSeeTableRecords([$salonPayrollRun]);

        $this->get('/app/'.$sinergiKarya->slug.'/employees/'.$salonEmployee->getKey().'/edit')->assertNotFound();
        $this->get('/app/'.$sinergiKarya->slug.'/payroll-runs/'.$salonPayrollRun->getKey())->assertNotFound();

        $this->flushSession();

        /** Assert Gaya Studio sees only Gaya Studio records. */
        $this->actingAs($salonOwner);
        Filament::setTenant($gayaStudio, isQuiet: true);

        Livewire::test(ListEmployees::class)
            ->assertCanSeeTableRecords([$salonEmployee])
            ->assertCanNotSeeTableRecords([$sinergiEmployee]);

        Livewire::test(ListPayrollRuns::class)
            ->assertCanSeeTableRecords([$salonPayrollRun])
            ->assertCanNotSeeTableRecords([$sinergiPayrollRun]);
    }
}
