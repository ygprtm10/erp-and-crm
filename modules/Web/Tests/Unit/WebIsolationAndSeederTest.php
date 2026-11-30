<?php

declare(strict_types=1);

namespace Modules\Web\Tests\Unit;

use App\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Transaction\Enums\KitchenStatus;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\PosTable;
use Modules\Web\Database\Seeders\WebDemoSeeder;
use Modules\Web\Enums\WebAccentColor;
use Modules\Web\Models\LaundryStageTemplate;
use Modules\Web\Models\WebBanner;
use Modules\Web\Models\WebSite;
use Tests\TestCase;

/**
 * Unit and integration tests verifying BelongsToCompany tenant scoping and WebDemoSeeder idempotency.
 */
class WebIsolationAndSeederTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure WebSite, WebBanner, and LaundryStageTemplate strictly enforce BelongsToCompany scoping.
     */
    public function test_web_models_isolate_records_per_active_filament_tenant(): void
    {
        $companyA = Company::factory()->create(['slug' => 'tenant-alpha']);
        $companyB = Company::factory()->create(['slug' => 'tenant-beta']);

        WebSite::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyA->getKey(),
            'site_title' => 'Alpha Site',
            'accent_color' => WebAccentColor::Slate,
            'is_published' => true,
        ]);
        WebSite::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyB->getKey(),
            'site_title' => 'Beta Site',
            'accent_color' => WebAccentColor::Blue,
            'is_published' => true,
        ]);

        WebBanner::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyA->getKey(),
            'title' => 'Banner Alpha',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        WebBanner::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyB->getKey(),
            'title' => 'Banner Beta',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        LaundryStageTemplate::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyA->getKey(),
            'code' => 'WASHING',
            'name' => 'Cuci Alpha',
            'sort_order' => 1,
        ]);
        LaundryStageTemplate::query()->withoutGlobalScope('company')->create([
            'company_id' => $companyB->getKey(),
            'code' => 'WASHING',
            'name' => 'Cuci Beta',
            'sort_order' => 1,
        ]);

        Filament::setTenant($companyA, isQuiet: true);

        try {
            $this->assertSame(['Alpha Site'], WebSite::query()->pluck('site_title')->all());
            $this->assertSame(['Banner Alpha'], WebBanner::query()->pluck('title')->all());
            $this->assertSame(['Cuci Alpha'], LaundryStageTemplate::query()->pluck('name')->all());
        } finally {
            Filament::setTenant(null, isQuiet: true);
        }
    }

    /**
     * Ensure DatabaseSeeder + WebDemoSeeder is idempotent, publishes 8 web storefronts, and seeds QR/Laundry per domain.
     */
    public function test_web_demo_seeder_is_idempotent_and_preserves_module_boundaries(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(WebDemoSeeder::class);

        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $sinergiKarya = Company::query()->where('slug', 'sinergi-karya')->firstOrFail();
        $kopiNusantara = Company::query()->where('slug', 'kopi-nusantara')->firstOrFail();
        $kilatLaundry = Company::query()->where('slug', 'kilat-laundry')->firstOrFail();
        $nusantaraGroup = Company::query()->where('slug', 'nusantara-group')->firstOrFail();

        /** Assert Toko Maju and PT Sinergi Karya remain without web, qr_order, laundry, or published web_sites. */
        foreach ([$tokoMaju, $sinergiKarya] as $excluded) {
            $this->assertFalse($excluded->hasActiveModule('web'));
            $this->assertFalse($excluded->hasActiveModule('qr_order'));
            $this->assertFalse($excluded->hasActiveModule('laundry'));
            $this->assertSame(0, WebSite::query()->withoutGlobalScope('company')->where('company_id', $excluded->getKey())->count());
        }

        /** Assert all 8 web-enabled tenants have published storefronts. */
        $webSlugs = ['gym-sehat', 'kilat-laundry', 'kost-harmoni', 'bimbel-cerdas', 'prima-service', 'kopi-nusantara', 'gaya-studio', 'nusantara-group'];
        foreach ($webSlugs as $slug) {
            $company = Company::query()->where('slug', $slug)->firstOrFail();
            $this->assertTrue($company->hasActiveModule('web'));
            $this->assertSame(1, WebSite::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->where('is_published', true)->count());
        }

        /** Assert Kopi Nusantara and Nusantara Group have deterministic QR tables and queued KDS orders. */
        $kopiTable = PosTable::query()->withoutGlobalScope('company')->where('qr_token', 'qr_demo_kopi_meja_01')->first();
        $this->assertInstanceOf(PosTable::class, $kopiTable);
        $this->assertSame($kopiNusantara->getKey(), $kopiTable->company_id);

        $kopiQrOrder = Order::query()
            ->withoutGlobalScope('company')
            ->with(['items' => static fn ($query) => $query->withoutGlobalScope('company')])
            ->where('company_id', $kopiNusantara->getKey())
            ->where('channel', OrderChannel::QrOrder->value)
            ->first();
        $this->assertInstanceOf(Order::class, $kopiQrOrder);
        $this->assertSame(KitchenStatus::Queued, $kopiQrOrder->items->first()->kitchen_status);

        $nusantaraTable = PosTable::query()->withoutGlobalScope('company')->where('qr_token', 'qr_demo_nusantara_meja_01')->first();
        $this->assertInstanceOf(PosTable::class, $nusantaraTable);
        $this->assertSame($nusantaraGroup->getKey(), $nusantaraTable->company_id);

        /** Assert Kilat Laundry and Nusantara Group have 5 laundry stages and 3.50 kg RAK-A2 laundry orders. */
        foreach ([$kilatLaundry, $nusantaraGroup] as $laundryCompany) {
            $this->assertSame(5, LaundryStageTemplate::query()->withoutGlobalScope('company')->where('company_id', $laundryCompany->getKey())->count());

            $laundryOrder = Order::query()
                ->withoutGlobalScope('company')
                ->with(['items' => static fn ($query) => $query->withoutGlobalScope('company')])
                ->where('company_id', $laundryCompany->getKey())
                ->where('channel', OrderChannel::Laundry->value)
                ->first();

            $this->assertInstanceOf(Order::class, $laundryOrder);
            $this->assertSame('3.50', $laundryOrder->items->first()->qty);
            $this->assertSame('RAK-A2', $laundryOrder->rack_location);
            $this->assertNotNull($laundryOrder->estimated_ready_at);
        }
    }
}
