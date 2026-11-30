<?php

declare(strict_types=1);

namespace Modules\Iot\Database\Seeders;

use App\Models\Company;
use Illuminate\Database\Seeder;
use Modules\Core\Models\Branch;
use Modules\Hris\Models\Attendance;
use Modules\Hris\Models\Employee;
use Modules\Iot\Enums\IotDeviceStatus;
use Modules\Iot\Enums\IotDeviceType;
use Modules\Iot\Enums\IotLogStatus;
use Modules\Iot\Enums\IotScanType;
use Modules\Iot\Models\IotAttendanceLog;
use Modules\Iot\Models\IotDevice;

/**
 * Idempotently seeds ESP32 devices, employee RFID UIDs, and sample scan logs strictly for IoT-enabled demo tenants.
 */
class IotDemoSeeder extends Seeder
{
    /**
     * Deterministic demo plaintext token for PT Sinergi Karya ESP32 attendance terminal.
     */
    public const string DEMO_PLAIN_TOKEN = 'iot_demo_sinergi_esp32_token';

    /**
     * Deterministic demo plaintext token for Nusantara Group ESP32 attendance terminal.
     */
    public const string DEMO_NUSANTARA_PLAIN_TOKEN = 'iot_demo_nusantara_esp32_token';

    /**
     * Run the database seeds strictly in local and testing environments.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $targets = [
            'sinergi-karya' => [
                'device_code' => 'ESP32-SINERGI-01',
                'device_name' => 'ESP32 Lobby PT Sinergi Karya',
                'plain_token' => self::DEMO_PLAIN_TOKEN,
                'mac_address' => 'AA:BB:CC:DD:EE:01',
                'uid_emp1' => 'UID-SINERGI-001',
                'uid_emp2' => 'UID-SINERGI-002',
                'uid_unregistered' => 'UID-SINERGI-NEW-999',
            ],
            'nusantara-group' => [
                'device_code' => 'ESP32-NUSANTARA-01',
                'device_name' => 'ESP32 Lobby Nusantara Group',
                'plain_token' => self::DEMO_NUSANTARA_PLAIN_TOKEN,
                'mac_address' => 'AA:BB:CC:DD:EE:02',
                'uid_emp1' => 'UID-NUSANTARA-001',
                'uid_emp2' => 'UID-NUSANTARA-002',
                'uid_unregistered' => 'UID-NUSANTARA-NEW-999',
            ],
        ];

        foreach ($targets as $slug => $config) {
            $company = Company::query()->where('slug', $slug)->first();

            if (! $company instanceof Company || ! $company->hasActiveModule('iot')) {
                continue;
            }

            $this->seedCompanyIot($company, $config);
        }
    }

    /**
     * Provision deterministic ESP32 hardware device, employee RFID UIDs, and sample scan logs for one tenant.
     *
     * @param  array{
     *     device_code: string,
     *     device_name: string,
     *     plain_token: string,
     *     mac_address: string,
     *     uid_emp1: string,
     *     uid_emp2: string,
     *     uid_unregistered: string
     * }  $config
     */
    private function seedCompanyIot(Company $company, array $config): void
    {
        $companyId = (int) $company->getKey();
        $mainBranch = Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->orderByDesc('is_main')
            ->orderBy('id')
            ->first();

        $empOne = Employee::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('employee_code', 'EMP-001')
            ->first();

        if ($empOne instanceof Employee) {
            $empOne->update(['rfid_uid' => $config['uid_emp1']]);
        }

        $empTwo = Employee::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('employee_code', 'EMP-002')
            ->first();

        if ($empTwo instanceof Employee) {
            $empTwo->update(['rfid_uid' => $config['uid_emp2']]);
        }

        /** Upsert the deterministic local demo ESP32 device storing only the SHA-256 hash. */
        $device = IotDevice::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                [
                    'company_id' => $companyId,
                    'device_code' => $config['device_code'],
                ],
                [
                    'branch_id' => $mainBranch?->getKey(),
                    'name' => $config['device_name'],
                    'device_type' => IotDeviceType::AttendanceRfid,
                    'api_token_hash' => hash('sha256', $config['plain_token']),
                    'token_prefix' => substr($config['plain_token'], 0, 12),
                    'firmware_version' => '1.0.0',
                    'mac_address' => $config['mac_address'],
                    'last_ip_address' => '127.0.0.1',
                    'status' => IotDeviceStatus::Active,
                    'cooldown_seconds' => 60,
                    'last_heartbeat_at' => now(),
                    'notes' => "Demo ESP32 attendance terminal for {$company->name}",
                ],
            );

        /** Seed two sample logs idempotently (one processed and one unregistered UID for card binding). */
        $hasLogs = IotAttendanceLog::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('iot_device_id', $device->getKey())
            ->exists();

        if ($hasLogs) {
            return;
        }

        $empOneAttendance = $empOne instanceof Employee
            ? Attendance::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('employee_id', $empOne->getKey())
                ->latest('attendance_date')
                ->first()
            : null;

        $processedAt = now()->subMinutes(15);

        IotAttendanceLog::query()
            ->withoutGlobalScope('company')
            ->create([
                'company_id' => $companyId,
                'iot_device_id' => $device->getKey(),
                'employee_id' => $empOne?->getKey(),
                'attendance_id' => $empOneAttendance?->getKey(),
                'scanned_uid' => $config['uid_emp1'],
                'scan_type' => IotScanType::ClockIn,
                'status' => IotLogStatus::Processed,
                'device_timestamp' => $processedAt,
                'processed_at' => $processedAt,
                'raw_payload' => [
                    'uid' => $config['uid_emp1'],
                    'device_timestamp' => $processedAt->toIso8601String(),
                ],
                'response_message' => 'Absen Masuk OK',
            ]);

        $unregisteredAt = now()->subMinutes(5);

        IotAttendanceLog::query()
            ->withoutGlobalScope('company')
            ->create([
                'company_id' => $companyId,
                'iot_device_id' => $device->getKey(),
                'employee_id' => null,
                'attendance_id' => null,
                'scanned_uid' => $config['uid_unregistered'],
                'scan_type' => IotScanType::Unknown,
                'status' => IotLogStatus::UnregisteredUid,
                'device_timestamp' => $unregisteredAt,
                'processed_at' => $unregisteredAt,
                'raw_payload' => [
                    'uid' => $config['uid_unregistered'],
                    'device_timestamp' => $unregisteredAt->toIso8601String(),
                ],
                'response_message' => 'Kartu Tidak Terdaftar',
            ]);
    }
}
