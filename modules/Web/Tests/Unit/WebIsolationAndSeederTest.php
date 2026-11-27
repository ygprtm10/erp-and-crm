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
     * Ensure DatabaseSeeder + WebDemoSeeder is idempotent, enables Toko Maju modules only, and seeds demo records.
     */
    public function test_web_demo_seeder_is_idempotent_and_preserves_gym_sehat_module_isolation(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(WebDemoSeeder::class);

        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();

        $this->assertTrue($tokoMaju->hasActiveModule('web'));
        $this->assertTrue($tokoMaju->hasActiveModule('qr_order'));
        $this->assertTrue($tokoMaju->hasActiveModule('laundry'));

        $this->assertFalse($gymSehat->hasActiveModule('web'));
        $this->assertFalse($gymSehat->hasActiveModule('qr_order'));
        $this->assertFalse($gymSehat->hasActiveModule('laundry'));
        $this->assertTrue($gymSehat->hasActiveModule('membership'));

        $this->assertSame(1, WebSite::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('is_published', true)->count());
        $this->assertSame(2, WebBanner::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('is_active', true)->count());
        $this->assertSame(5, LaundryStageTemplate::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->count());

        $demoTable = PosTable::query()->withoutGlobalScope('company')->where('qr_token', 'qr_demo_meja_01')->first();
        $this->assertInstanceOf(PosTable::class, $demoTable);
        $this->assertSame($tokoMaju->getKey(), $demoTable->company_id);

        $qrOrder = Order::query()
            ->withoutGlobalScope('company')
            ->with(['items' => static fn ($query) => $query->withoutGlobalScope('company')])
            ->where('company_id', $tokoMaju->getKey())
            ->where('channel', OrderChannel::QrOrder->value)
            ->first();

        $this->assertInstanceOf(Order::class, $qrOrder);
        $this->assertSame(KitchenStatus::Queued, $qrOrder->items->first()->kitchen_status);

        $laundryOrder = Order::query()
            ->withoutGlobalScope('company')
            ->with(['items' => static fn ($query) => $query->withoutGlobalScope('company')])
            ->where('company_id', $tokoMaju->getKey())
            ->where('channel', OrderChannel::Laundry->value)
            ->first();

        $this->assertInstanceOf(Order::class, $laundryOrder);
        $this->assertSame('3.50', $laundryOrder->items->first()->qty);
        $this->assertSame('RAK-A2', $laundryOrder->rack_location);
        $this->assertNotNull($laundryOrder->estimated_ready_at);
    }
}

