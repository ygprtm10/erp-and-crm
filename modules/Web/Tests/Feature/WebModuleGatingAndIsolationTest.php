<?php

declare(strict_types=1);

namespace Modules\Web\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Transaction\Filament\Resources\PosTableResource;
use Modules\Web\Filament\Pages\KitchenDisplayPage;
use Modules\Web\Filament\Pages\LaundryOperationsPage;
use Modules\Web\Filament\Pages\WebsiteSettingsPage;
use Modules\Web\Filament\Resources\LaundryStageTemplateResource;
use Modules\Web\Filament\Resources\LaundryStageTemplateResource\Pages\ListLaundryStageTemplates;
use Modules\Web\Filament\Resources\WebBannerResource;
use Modules\Web\Filament\Resources\WebBannerResource\Pages\CreateWebBanner;
use Modules\Web\Filament\Resources\WebBannerResource\Pages\ListWebBanners;
use Modules\Web\Filament\WebPlugin;
use Modules\Web\Models\LaundryStageTemplate;
use Modules\Web\Models\WebBanner;
use Modules\Web\Models\WebSite;
use Tests\TestCase;

/**
 * Feature tests verifying WebPlugin registration, RequiresModule 403 gating, and cross-tenant isolation.
 */
class WebModuleGatingAndIsolationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure Toko Maju accesses all Web, KDS, Laundry, and PosTable pages while Gym Sehat receives 403 Forbidden.
     */
    public function test_requires_module_grants_toko_maju_and_forbids_gym_sehat_across_all_web_qr_and_laundry_routes(): void
    {
        $this->seed(DatabaseSeeder::class);

        $appPanel = Filament::getPanel('app');
        $this->assertTrue($appPanel->hasPlugin('web'));
        $this->assertSame('web', WebPlugin::make()->getId());

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();

        $pages = [
            WebsiteSettingsPage::class,
            KitchenDisplayPage::class,
            LaundryOperationsPage::class,
        ];

        $resources = [
            WebBannerResource::class,
            LaundryStageTemplateResource::class,
            PosTableResource::class,
        ];

        /** Assert Toko Maju accesses all Web, KDS, Laundry, and PosTable routes. */
        $this->actingAs($owner1);
        Filament::setCurrentPanel($appPanel);
        Filament::setTenant($tokoMaju, isQuiet: true);

        foreach ($pages as $pageClass) {
            $this->assertTrue($pageClass::canAccess());
            $this->get($pageClass::getUrl(['tenant' => $tokoMaju]))->assertOk();
        }

        foreach ($resources as $resourceClass) {
            $this->assertTrue($resourceClass::canAccess());
            $this->get($resourceClass::getUrl('index', ['tenant' => $tokoMaju]))->assertOk();
        }

        $this->flushSession();

        /** Assert Gym Sehat receives 403 Forbidden across all Web, QR Order, and Laundry routes. */
        $this->actingAs($owner2);
        Filament::setTenant($gymSehat, isQuiet: true);

        foreach ($pages as $pageClass) {
            $this->assertFalse($pageClass::canAccess());
            $this->get($pageClass::getUrl(['tenant' => $gymSehat]))->assertForbidden();
        }

        foreach ($resources as $resourceClass) {
            $this->assertFalse($resourceClass::canAccess());
            $this->get($resourceClass::getUrl('index', ['tenant' => $gymSehat]))->assertForbidden();
        }
    }

    /**
     * Ensure WebsiteSettingsPage, WebBannerResource, and LaundryStageTemplateResource persist scoped records cleanly.
     */
    public function test_admin_pages_and_resources_update_website_settings_banners_and_stage_templates(): void
    {
        $this->seed(DatabaseSeeder::class);

        $appPanel = Filament::getPanel('app');
        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();

        $gymBanner = WebBanner::query()->withoutGlobalScope('company')->create([
            'company_id' => $gymSehat->getKey(),
            'title' => 'Banner Gym Rahasia',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->actingAs($owner1);
        Filament::setCurrentPanel($appPanel);
        Filament::setTenant($tokoMaju, isQuiet: true);

        Livewire::test(WebsiteSettingsPage::class)
            ->fillForm([
                'site_title' => 'Toko Maju Flagship',
                'tagline' => 'Kualitas Terjamin',
                'is_published' => true,
                'enable_online_order' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(
            'Toko Maju Flagship',
            WebSite::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->value('site_title'),
        );

        Livewire::test(CreateWebBanner::class)
            ->fillForm([
                'title' => 'Banner Baru Toko Maju',
                'subtitle' => 'Diskon Spesial',
                'sort_order' => 3,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $tokoBanner = WebBanner::query()->withoutGlobalScope('company')->where('title', 'Banner Baru Toko Maju')->firstOrFail();

        Livewire::test(ListWebBanners::class)
            ->assertCanSeeTableRecords([$tokoBanner])
            ->assertCanNotSeeTableRecords([$gymBanner]);

        LaundryStageTemplate::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->delete();
        $this->assertSame(0, LaundryStageTemplate::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->count());

        Livewire::test(ListLaundryStageTemplates::class)
            ->callAction('loadDefaultStages')
            ->assertNotified();

        $this->assertSame(5, LaundryStageTemplate::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->count());
    }
}

