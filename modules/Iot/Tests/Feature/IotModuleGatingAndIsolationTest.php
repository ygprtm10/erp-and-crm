<?php

declare(strict_types=1);

namespace Modules\Iot\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Iot\Filament\IotPlugin;
use Modules\Iot\Filament\Pages\IotMonitorPage;
use Modules\Iot\Filament\Resources\IotAttendanceLogResource;
use Modules\Iot\Filament\Resources\IotAttendanceLogResource\Pages\ListIotAttendanceLogs;
use Modules\Iot\Filament\Resources\IotDeviceResource;
use Modules\Iot\Filament\Resources\IotDeviceResource\Pages\ListIotDevices;
use Modules\Iot\Models\IotAttendanceLog;
use Modules\Iot\Models\IotDevice;
use Tests\TestCase;

/**
 * Feature tests verifying IotPlugin registration, RequiresModule 403 gating, and cross-tenant isolation.
 */
class IotModuleGatingAndIsolationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure PT Sinergi Karya accesses all IoT resources while Toko Maju and Gym Sehat receive 403 Forbidden.
     */
    public function test_requires_module_grants_sinergi_karya_and_forbids_toko_maju_and_gym_sehat(): void
    {
        /** Arrange seeded PT Sinergi Karya (iot active) and Toko Maju / Gym Sehat (iot inactive). */
        $this->seed(DatabaseSeeder::class);

        $appPanel = Filament::getPanel('app');
        $this->assertTrue($appPanel->hasPlugin('iot'));
        $this->assertSame('iot', IotPlugin::make()->getId());

        $officeOwner = User::query()->where('email', 'office@test.com')->firstOrFail();
        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();
        $sinergiKarya = Company::query()->where('slug', 'sinergi-karya')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();

        /** Act & Assert 1: PT Sinergi Karya owner accesses all IoT resources and the monitor guide page. */
        $this->actingAs($officeOwner);
        Filament::setCurrentPanel($appPanel);
        Filament::setTenant($sinergiKarya, isQuiet: true);

        $this->assertTrue(IotDeviceResource::canAccess());
        $this->assertTrue(IotAttendanceLogResource::canAccess());
        $this->assertTrue(IotMonitorPage::canAccess());

        $this->get(IotDeviceResource::getUrl('index', ['tenant' => $sinergiKarya]))->assertOk();
        $this->get(IotDeviceResource::getUrl('create', ['tenant' => $sinergiKarya]))->assertOk();
        $this->get(IotAttendanceLogResource::getUrl('index', ['tenant' => $sinergiKarya]))->assertOk();

        $this->get(IotMonitorPage::getUrl(['tenant' => $sinergiKarya]))
            ->assertOk()
            ->assertSee('Panduan Endpoint API ESP32')
            ->assertSee('/api/v1/iot/heartbeat')
            ->assertSee('/api/v1/iot/attendance/tap');

        $this->flushSession();

        /** Act & Assert 2: Toko Maju and Gym Sehat owners receive 403 Forbidden on every IoT route. */
        foreach ([[$owner1, $tokoMaju], [$owner2, $gymSehat]] as [$deniedUser, $deniedCompany]) {
            $this->actingAs($deniedUser);
            Filament::setTenant($deniedCompany, isQuiet: true);

            $this->assertFalse(IotDeviceResource::canAccess());
            $this->assertFalse(IotAttendanceLogResource::canAccess());
            $this->assertFalse(IotMonitorPage::canAccess());

            $this->get(IotDeviceResource::getUrl('index', ['tenant' => $deniedCompany]))->assertForbidden();
            $this->get(IotAttendanceLogResource::getUrl('index', ['tenant' => $deniedCompany]))->assertForbidden();
            $this->get(IotMonitorPage::getUrl(['tenant' => $deniedCompany]))->assertForbidden();

            $this->flushSession();
        }
    }

    /**
     * Ensure IoT devices and tap logs remain strictly isolated across active IoT tenants.
     */
    public function test_iot_resources_enforce_cross_tenant_isolation_between_active_iot_tenants(): void
    {
        /** Arrange seeded PT Sinergi Karya and Nusantara Group (both have iot active with seeded devices/logs). */
        $this->seed(DatabaseSeeder::class);

        $officeOwner = User::query()->where('email', 'office@test.com')->firstOrFail();
        $enterpriseOwner = User::query()->where('email', 'enterprise@test.com')->firstOrFail();
        $sinergiKarya = Company::query()->where('slug', 'sinergi-karya')->firstOrFail();
        $nusantaraGroup = Company::query()->where('slug', 'nusantara-group')->firstOrFail();

        $sinergiDevice = IotDevice::query()->withoutGlobalScope('company')
            ->where('company_id', $sinergiKarya->getKey())
            ->firstOrFail();
        $sinergiLog = IotAttendanceLog::query()->withoutGlobalScope('company')
            ->where('company_id', $sinergiKarya->getKey())
            ->firstOrFail();

        $nusantaraDevice = IotDevice::query()->withoutGlobalScope('company')
            ->where('company_id', $nusantaraGroup->getKey())
            ->firstOrFail();
        $nusantaraLog = IotAttendanceLog::query()->withoutGlobalScope('company')
            ->where('company_id', $nusantaraGroup->getKey())
            ->firstOrFail();

        /** Assert PT Sinergi Karya sees only its own devices/logs and gets 404 for Nusantara device edit URL. */
        $this->actingAs($officeOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($sinergiKarya, isQuiet: true);

        Livewire::test(ListIotDevices::class)
            ->assertCanSeeTableRecords([$sinergiDevice])
            ->assertCanNotSeeTableRecords([$nusantaraDevice]);

        Livewire::test(ListIotAttendanceLogs::class)
            ->assertCanSeeTableRecords([$sinergiLog])
            ->assertCanNotSeeTableRecords([$nusantaraLog]);

        $this->get('/app/'.$sinergiKarya->slug.'/iot-devices/'.$nusantaraDevice->getKey().'/edit')->assertNotFound();

        $this->flushSession();

        /** Assert Nusantara Group sees only Nusantara Group devices and logs. */
        $this->actingAs($enterpriseOwner);
        Filament::setTenant($nusantaraGroup, isQuiet: true);

        Livewire::test(ListIotDevices::class)
            ->assertCanSeeTableRecords([$nusantaraDevice])
            ->assertCanNotSeeTableRecords([$sinergiDevice]);

        Livewire::test(ListIotAttendanceLogs::class)
            ->assertCanSeeTableRecords([$nusantaraLog])
            ->assertCanNotSeeTableRecords([$sinergiLog]);
    }
}
