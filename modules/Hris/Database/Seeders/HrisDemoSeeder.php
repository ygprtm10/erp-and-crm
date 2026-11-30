<?php

declare(strict_types=1);

namespace Modules\Hris\Database\Seeders;

use App\Models\Company;
use Illuminate\Database\Seeder;
use Modules\Core\Models\Branch;
use Modules\Hris\Enums\AttendanceSource;
use Modules\Hris\Enums\EmploymentStatus;
use Modules\Hris\Enums\LeaveType;
use Modules\Hris\Enums\PtkpStatus;
use Modules\Hris\Models\Department;
use Modules\Hris\Models\Employee;
use Modules\Hris\Models\LeaveRequest;
use Modules\Hris\Models\PayrollRun;
use Modules\Hris\Models\Position;
use Modules\Hris\Models\WorkShift;
use Modules\Hris\Services\AttendanceService;
use Modules\Hris\Services\LeaveRequestService;
use Modules\Hris\Services\PayrollCalculationService;

/**
 * Idempotently seeds HRIS departments, positions, shifts, employees, attendances, leave, and draft payroll only for HRIS-enabled tenants.
 */
class HrisDemoSeeder extends Seeder
{
    /**
     * Run the database seeds strictly in local and testing environments.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $attendanceService = app(AttendanceService::class);
        $leaveService = app(LeaveRequestService::class);
        $payrollService = app(PayrollCalculationService::class);

        foreach ($this->companyProfiles() as $slug => $profile) {
            $company = Company::query()->where('slug', $slug)->first();

            if (! $company instanceof Company || ! $company->hasActiveModule('hris')) {
                continue;
            }

            $this->seedCompanyHris($company, $profile, $attendanceService, $leaveService, $payrollService);
        }
    }

    /**
     * Seed complete HRIS operational fixtures for one HRIS-active company.
     *
     * @param  array<string, mixed>  $profile
     */
    private function seedCompanyHris(
        Company $company,
        array $profile,
        AttendanceService $attendanceService,
        LeaveRequestService $leaveService,
        PayrollCalculationService $payrollService,
    ): void {
        $companyId = (int) $company->getKey();
        $mainBranch = Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->orderByDesc('is_main')
            ->orderBy('id')
            ->first();

        $primaryDepartment = Department::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'code' => $profile['dept1']['code']],
                [
                    'name' => $profile['dept1']['name'],
                    'description' => $profile['dept1']['description'],
                    'is_active' => true,
                ],
            );

        $secondaryDepartment = Department::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'code' => $profile['dept2']['code']],
                [
                    'name' => $profile['dept2']['name'],
                    'description' => $profile['dept2']['description'],
                    'is_active' => true,
                ],
            );

        $leadPosition = Position::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'code' => $profile['pos1']['code']],
                [
                    'department_id' => $primaryDepartment->getKey(),
                    'name' => $profile['pos1']['name'],
                    'base_salary_min' => '5500000.0000',
                    'base_salary_max' => '14000000.0000',
                ],
            );

        $staffPosition = Position::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'code' => $profile['pos2']['code']],
                [
                    'department_id' => $secondaryDepartment->getKey(),
                    'name' => $profile['pos2']['name'],
                    'base_salary_min' => '3500000.0000',
                    'base_salary_max' => '7500000.0000',
                ],
            );

        $regularShift = WorkShift::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'name' => 'Shift Reguler Pagi'],
                [
                    'clock_in_time' => '08:00:00',
                    'clock_out_time' => '17:00:00',
                    'late_tolerance_minutes' => 15,
                    'is_overnight' => false,
                ],
            );

        $employeeOne = Employee::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'employee_code' => 'EMP-001'],
                [
                    'branch_id' => $mainBranch?->getKey(),
                    'department_id' => $primaryDepartment->getKey(),
                    'position_id' => $leadPosition->getKey(),
                    'work_shift_id' => $regularShift->getKey(),
                    'full_name' => $profile['emp1']['full_name'],
                    'email' => $profile['emp1']['email'],
                    'phone' => $profile['emp1']['phone'],
                    'ptkp_status' => PtkpStatus::Tk0,
                    'base_salary' => $profile['emp1']['base_salary'],
                    'fixed_allowance' => $profile['emp1']['fixed_allowance'],
                    'enable_pph21' => $profile['statutory'],
                    'enable_bpjs_kesehatan' => $profile['statutory'],
                    'enable_bpjs_ketenagakerjaan' => $profile['statutory'],
                    'employment_status' => EmploymentStatus::Active,
                    'join_date' => now()->subYear()->toDateString(),
                    'bank_name' => 'BCA',
                    'bank_account_number' => $profile['emp1']['bank_account'],
                    'bank_account_holder' => $profile['emp1']['full_name'],
                ],
            );

        $employeeTwo = Employee::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'employee_code' => 'EMP-002'],
                [
                    'branch_id' => $mainBranch?->getKey(),
                    'department_id' => $secondaryDepartment->getKey(),
                    'position_id' => $staffPosition->getKey(),
                    'work_shift_id' => $regularShift->getKey(),
                    'full_name' => $profile['emp2']['full_name'],
                    'email' => $profile['emp2']['email'],
                    'phone' => $profile['emp2']['phone'],
                    'ptkp_status' => PtkpStatus::K1,
                    'base_salary' => $profile['emp2']['base_salary'],
                    'fixed_allowance' => $profile['emp2']['fixed_allowance'],
                    'enable_pph21' => false,
                    'enable_bpjs_kesehatan' => false,
                    'enable_bpjs_ketenagakerjaan' => false,
                    'employment_status' => EmploymentStatus::Active,
                    'join_date' => now()->subMonths(6)->toDateString(),
                    'bank_name' => 'Mandiri',
                    'bank_account_number' => $profile['emp2']['bank_account'],
                    'bank_account_holder' => $profile['emp2']['full_name'],
                ],
            );

        $dayOne = now()->startOfMonth();
        $dayTwo = $dayOne->copy()->addDay();

        /** Seed current-month attendance logs idempotently (day 1 on-time + overtime, day 2 late). */
        $attendanceService->recordClockIn(
            employee: $employeeOne,
            clockInAt: $dayOne->copy()->setTime(7, 55),
            source: AttendanceSource::Manual,
            branch: $mainBranch,
            shift: $regularShift,
        );
        $attendanceService->recordClockOut(
            employee: $employeeOne,
            clockOutAt: $dayOne->copy()->setTime(18, 0),
            source: AttendanceSource::Manual,
        );

        $attendanceService->recordClockIn(
            employee: $employeeTwo,
            clockInAt: $dayTwo->copy()->setTime(8, 25),
            source: AttendanceSource::Web,
            branch: $mainBranch,
            shift: $regularShift,
        );
        $attendanceService->recordClockOut(
            employee: $employeeTwo,
            clockOutAt: $dayTwo->copy()->setTime(17, 0),
            source: AttendanceSource::Web,
        );

        /** Seed one pending leave request idempotently. */
        $leaveStart = $dayOne->copy()->addDays(10)->toDateString();
        $leaveExists = LeaveRequest::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeTwo->getKey())
            ->whereDate('start_date', $leaveStart)
            ->exists();

        if (! $leaveExists) {
            $leaveService->submitLeave(
                employee: $employeeTwo,
                type: LeaveType::Annual,
                startDate: $leaveStart,
                endDate: $dayOne->copy()->addDays(11)->toDateString(),
                reason: 'Keperluan keluarga terencana',
            );
        }

        /** Generate one draft payroll run once for the current month using company statutory defaults. */
        $periodMonth = (int) now()->month;
        $periodYear = (int) now()->year;
        $seedPayrollNumber = sprintf('PAY-SEED-%04d%02d-001', $periodYear, $periodMonth);

        $payrollExists = PayrollRun::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('payroll_number', $seedPayrollNumber)
            ->exists();

        if (! $payrollExists) {
            $payrollService->generatePayrollRun(
                company: $company,
                periodMonth: $periodMonth,
                periodYear: $periodYear,
                branch: $mainBranch,
                applyPph21: $profile['statutory'],
                applyBpjs: $profile['statutory'],
                payrollNumber: $seedPayrollNumber,
                notes: "Seeded draft payroll for {$company->name}",
            );
        }
    }

    /**
     * Define tailored department, position, and employee profiles for all HRIS-active demo tenants.
     *
     * @return array<string, array<string, mixed>>
     */
    private function companyProfiles(): array
    {
        return [
            'sinergi-karya' => [
                'statutory' => true,
                'dept1' => ['code' => 'OPS', 'name' => 'Operasional & Manajemen', 'description' => 'Corporate operations and executive administration'],
                'dept2' => ['code' => 'FIN', 'name' => 'Keuangan & SDM', 'description' => 'Finance, tax compliance, and human resources'],
                'pos1' => ['code' => 'MGR', 'name' => 'Operations Manager'],
                'pos2' => ['code' => 'STF', 'name' => 'HR & Finance Staff'],
                'emp1' => [
                    'full_name' => 'Rina Wijaya',
                    'email' => 'rina@sinergikarya.test',
                    'phone' => '081233330001',
                    'base_salary' => '8000000.0000',
                    'fixed_allowance' => '1000000.0000',
                    'bank_account' => '1234567001',
                ],
                'emp2' => [
                    'full_name' => 'Dedi Kurniawan',
                    'email' => 'dedi@sinergikarya.test',
                    'phone' => '081233330002',
                    'base_salary' => '4500000.0000',
                    'fixed_allowance' => '500000.0000',
                    'bank_account' => '8880001002',
                ],
            ],
            'bimbel-cerdas' => [
                'statutory' => false,
                'dept1' => ['code' => 'ACD', 'name' => 'Akademik & Pengajaran', 'description' => 'Teaching instructors and curriculum coordinators'],
                'dept2' => ['code' => 'ADM', 'name' => 'Administrasi Siswa', 'description' => 'Student registration and front-office support'],
                'pos1' => ['code' => 'TUTOR', 'name' => 'Tutor Senior UTBK'],
                'pos2' => ['code' => 'ADMIN', 'name' => 'Admin Akademik'],
                'emp1' => [
                    'full_name' => 'Bagas Nugroho',
                    'email' => 'bagas@bimbelcerdas.test',
                    'phone' => '081233330101',
                    'base_salary' => '6000000.0000',
                    'fixed_allowance' => '750000.0000',
                    'bank_account' => '2234567001',
                ],
                'emp2' => [
                    'full_name' => 'Maya Sari',
                    'email' => 'maya@bimbelcerdas.test',
                    'phone' => '081233330102',
                    'base_salary' => '4000000.0000',
                    'fixed_allowance' => '300000.0000',
                    'bank_account' => '2234567002',
                ],
            ],
            'prima-service' => [
                'statutory' => false,
                'dept1' => ['code' => 'TEC', 'name' => 'Tim Teknis & Proyek', 'description' => 'Field technicians and project engineers'],
                'dept2' => ['code' => 'CS', 'name' => 'Layanan Klien', 'description' => 'Client billing and service scheduling'],
                'pos1' => ['code' => 'LEAD', 'name' => 'Teknisi Senior'],
                'pos2' => ['code' => 'SUP', 'name' => 'Koordinator Servis'],
                'emp1' => [
                    'full_name' => 'Hadi Saputra',
                    'email' => 'hadi@primaservice.test',
                    'phone' => '081233330201',
                    'base_salary' => '6500000.0000',
                    'fixed_allowance' => '800000.0000',
                    'bank_account' => '3234567001',
                ],
                'emp2' => [
                    'full_name' => 'Lina Marlina',
                    'email' => 'lina@primaservice.test',
                    'phone' => '081233330202',
                    'base_salary' => '4200000.0000',
                    'fixed_allowance' => '400000.0000',
                    'bank_account' => '3234567002',
                ],
            ],
            'kopi-nusantara' => [
                'statutory' => false,
                'dept1' => ['code' => 'BAR', 'name' => 'Bar & Kitchen', 'description' => 'Baristas, beverage prep, and kitchen staff'],
                'dept2' => ['code' => 'FOH', 'name' => 'Kasir & Pelayanan', 'description' => 'Front-of-house cashiers and table runners'],
                'pos1' => ['code' => 'BRS', 'name' => 'Head Barista'],
                'pos2' => ['code' => 'CSH', 'name' => 'Kasir Kafe'],
                'emp1' => [
                    'full_name' => 'Gilang Ramadhan',
                    'email' => 'gilang@kopinusantara.test',
                    'phone' => '081233330301',
                    'base_salary' => '5200000.0000',
                    'fixed_allowance' => '500000.0000',
                    'bank_account' => '4234567001',
                ],
                'emp2' => [
                    'full_name' => 'Sinta Dewi',
                    'email' => 'sinta@kopinusantara.test',
                    'phone' => '081233330302',
                    'base_salary' => '4000000.0000',
                    'fixed_allowance' => '350000.0000',
                    'bank_account' => '4234567002',
                ],
            ],
            'gaya-studio' => [
                'statutory' => false,
                'dept1' => ['code' => 'STY', 'name' => 'Kapster & Stylist', 'description' => 'Hairstylists, barbers, and grooming specialists'],
                'dept2' => ['code' => 'RCP', 'name' => 'Resepsionis & Kasir', 'description' => 'Front desk booking and POS settlement'],
                'pos1' => ['code' => 'KAP', 'name' => 'Master Kapster'],
                'pos2' => ['code' => 'RCP', 'name' => 'Frontdesk Kasir'],
                'emp1' => [
                    'full_name' => 'Arman Maulana',
                    'email' => 'arman@gayastudio.test',
                    'phone' => '081233330401',
                    'base_salary' => '5500000.0000',
                    'fixed_allowance' => '600000.0000',
                    'bank_account' => '5234567001',
                ],
                'emp2' => [
                    'full_name' => 'Nita Anggraini',
                    'email' => 'nita@gayastudio.test',
                    'phone' => '081233330402',
                    'base_salary' => '4000000.0000',
                    'fixed_allowance' => '400000.0000',
                    'bank_account' => '5234567002',
                ],
            ],
            'nusantara-group' => [
                'statutory' => false,
                'dept1' => ['code' => 'OPS', 'name' => 'Operasional Terpadu', 'description' => 'Cross-unit retail, F&B, and service operations'],
                'dept2' => ['code' => 'SLS', 'name' => 'Penjualan & Layanan', 'description' => 'Customer service and omnichannel sales'],
                'pos1' => ['code' => 'SPV', 'name' => 'Supervisor Operasional'],
                'pos2' => ['code' => 'STF', 'name' => 'Staff Operasional'],
                'emp1' => [
                    'full_name' => 'Yoga Pratama',
                    'email' => 'yoga@nusantaragroup.test',
                    'phone' => '081233330501',
                    'base_salary' => '7500000.0000',
                    'fixed_allowance' => '1000000.0000',
                    'bank_account' => '6234567001',
                ],
                'emp2' => [
                    'full_name' => 'Putri Wulandari',
                    'email' => 'putri@nusantaragroup.test',
                    'phone' => '081233330502',
                    'base_salary' => '4800000.0000',
                    'fixed_allowance' => '500000.0000',
                    'bank_account' => '6234567002',
                ],
            ],
        ];
    }
}
