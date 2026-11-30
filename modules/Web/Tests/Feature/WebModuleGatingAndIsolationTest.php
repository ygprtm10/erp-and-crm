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
use Modules\Web\Filament\Pages\LaundryIntakePage;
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
     * Ensure Nusantara Group accesses all Web, KDS, Laundry, and PosTable pages while Toko Maju and Gym Sehat receive 403.
     */
    public function test_requires_module_grants_nusantara_group_and_forbids_unsubscribed_tenants(): void
    {
        $this->seed(DatabaseSeeder::class);

        $appPanel = Filament::getPanel('app');
        $this->assertTrue($appPanel->hasPlugin('web'));
        $this->assertSame('web', WebPlugin::make()->getId());

        $enterpriseOwner = User::query()->where('email', 'enterprise@test.com')->firstOrFail();
        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();
        $nusantaraGroup = Company::query()->where('slug', 'nusantara-group')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();

        $pages = [
            WebsiteSettingsPage::class,
            KitchenDisplayPage::class,
            LaundryIntakePage::class,
            LaundryOperationsPage::class,
        ];

        $resources = [
            WebBannerResource::class,
            LaundryStageTemplateResource::class,
            PosTableResource::class,
        ];

        /** Assert Nusantara Group accesses all Web, KDS, Laundry, and PosTable routes. */
        $this->actingAs($enterpriseOwner);
        Filament::setCurrentPanel($appPanel);
        Filament::setTenant($nusantaraGroup, isQuiet: true);

        foreach ($pages as $pageClass) {
            $this->assertTrue($pageClass::canAccess());
            $this->get($pageClass::getUrl(['tenant' => $nusantaraGroup]))->assertOk();
        }

        foreach ($resources as $resourceClass) {
            $this->assertTrue($resourceClass::canAccess());
            $this->get($resourceClass::getUrl('index', ['tenant' => $nusantaraGroup]))->assertOk();
        }

        $this->flushSession();

        /** Assert Toko Maju receives 403 Forbidden across all Web, QR Order, and Laundry routes. */
        $this->actingAs($owner1);
        Filament::setTenant($tokoMaju, isQuiet: true);

        foreach ($pages as $pageClass) {
            $this->assertFalse($pageClass::canAccess());
            $this->get($pageClass::getUrl(['tenant' => $tokoMaju]))->assertForbidden();
        }

        foreach ($resources as $resourceClass) {
            $this->assertFalse($resourceClass::canAccess());
            $this->get($resourceClass::getUrl('index', ['tenant' => $tokoMaju]))->assertForbidden();
        }

        $this->flushSession();

        /** Assert Gym Sehat (web active, qr_order & laundry inactive) receives 403 Forbidden on KDS, Laundry, and PosTable. */
        $this->actingAs($owner2);
        Filament::setTenant($gymSehat, isQuiet: true);

        $this->assertTrue(WebsiteSettingsPage::canAccess());
        $this->assertFalse(KitchenDisplayPage::canAccess());
        $this->assertFalse(LaundryIntakePage::canAccess());
        $this->assertFalse(LaundryOperationsPage::canAccess());
        $this->assertFalse(LaundryStageTemplateResource::canAccess());
        $this->assertFalse(PosTableResource::canAccess());

        $this->get(KitchenDisplayPage::getUrl(['tenant' => $gymSehat]))->assertForbidden();
        $this->get(LaundryIntakePage::getUrl(['tenant' => $gymSehat]))->assertForbidden();
        $this->get(LaundryOperationsPage::getUrl(['tenant' => $gymSehat]))->assertForbidden();
        $this->get(LaundryStageTemplateResource::getUrl('index', ['tenant' => $gymSehat]))->assertForbidden();
        $this->get(PosTableResource::getUrl('index', ['tenant' => $gymSehat]))->assertForbidden();
    }

    /**
     * Ensure WebsiteSettingsPage, WebBannerResource, and LaundryStageTemplateResource persist scoped records cleanly.
     */
    public function test_admin_pages_and_resources_update_website_settings_banners_and_stage_templates(): void
    {
        $this->seed(DatabaseSeeder::class);

        $appPanel = Filament::getPanel('app');
        $enterpriseOwner = User::query()->where('email', 'enterprise@test.com')->firstOrFail();
        $nusantaraGroup = Company::query()->where('slug', 'nusantara-group')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();

        $gymBanner = WebBanner::query()->withoutGlobalScope('company')->create([
            'company_id' => $gymSehat->getKey(),
            'title' => 'Banner Gym Rahasia',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->actingAs($enterpriseOwner);
        Filament::setCurrentPanel($appPanel);
        Filament::setTenant($nusantaraGroup, isQuiet: true);

        Livewire::test(WebsiteSettingsPage::class)
            ->fillForm([
                'site_title' => 'Nusantara Flagship',
                'tagline' => 'Kualitas Terjamin',
                'is_published' => true,
                'enable_online_order' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(
            'Nusantara Flagship',
            WebSite::query()->withoutGlobalScope('company')->where('company_id', $nusantaraGroup->getKey())->value('site_title'),
        );

        Livewire::test(CreateWebBanner::class)
            ->fillForm([
                'title' => 'Banner Baru Nusantara',
                'subtitle' => 'Diskon Spesial',
                'sort_order' => 3,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $nusantaraBanner = WebBanner::query()->withoutGlobalScope('company')->where('title', 'Banner Baru Nusantara')->firstOrFail();

        Livewire::test(ListWebBanners::class)
            ->assertCanSeeTableRecords([$nusantaraBanner])
            ->assertCanNotSeeTableRecords([$gymBanner]);

        LaundryStageTemplate::query()->withoutGlobalScope('company')->where('company_id', $nusantaraGroup->getKey())->delete();
        $this->assertSame(0, LaundryStageTemplate::query()->withoutGlobalScope('company')->where('company_id', $nusantaraGroup->getKey())->count());

        Livewire::test(ListLaundryStageTemplates::class)
            ->callAction('loadDefaultStages')
            ->assertNotified();

        $this->assertSame(5, LaundryStageTemplate::query()->withoutGlobalScope('company')->where('company_id', $nusantaraGroup->getKey())->count());
    }
}
