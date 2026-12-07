<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Platform\Filament\Admin\Pages\LandingCmsSettingsPage;
use Modules\Platform\Models\LandingSiteSetting;
use Modules\Platform\Models\PlatformAuditLog;
use Modules\Platform\Services\PlatformBrandingService;
use Tests\TestCase;

/**
 * Verifies real-time brand name synchronization, dual primary theme colors (/app vs /backoffice vs Landing), and two-way Dark Mode localStorage sync.
 */
class PlatformBrandingAndThemeSyncTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset active Filament tenant context after each test.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);

        parent::tearDown();
    }

    /**
     * Ensure saving brand_name and dual primary colors via LandingCmsSettingsPage updates /app, /backoffice, /, and /harga immediately with two-way Dark Mode listeners.
     */
    public function test_branding_dual_primary_colors_and_dark_mode_sync_apply_across_app_backoffice_and_public_pages(): void
    {
        $this->seed(DatabaseSeeder::class);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();

        /** Step 1: Update brand_name = NusaERP, app_primary_color = #059669, backoffice_primary_color = #E11D48 via LandingCmsSettingsPage. */
        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(LandingCmsSettingsPage::class)
            ->fillForm([
                'brand_name' => 'NusaERP',
                'app_primary_color' => '#059669',
                'backoffice_primary_color' => '#E11D48',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = LandingSiteSetting::current()->refresh();
        $this->assertSame('NusaERP', $settings->brand_name);
        $this->assertSame('#059669', $settings->app_primary_color);
        $this->assertSame('#E11D48', $settings->backoffice_primary_color);

        $this->assertDatabaseHas('platform_audit_logs', [
            'action' => 'landing_settings.updated',
            'subject_type' => 'LandingSiteSetting',
        ]);

        $emerald600 = Color::hex('#059669')[600];
        $rose600 = Color::hex('#E11D48')[600];

        /** Step 2: Verify /app/rusunawa-sejahtera renders "NusaERP" (not default "Laravel"), uses #059669 palette, and includes Dark Mode storage sync listener. */
        $this->flushSession();
        $appResponse = $this->actingAs($rusunawaOwner)
            ->get('/app/'.$rusunawa->slug)
            ->assertOk();

        $appHtml = (string) $appResponse->getContent();
        $this->assertStringContainsString('NusaERP', $appHtml);
        $this->assertStringNotContainsString('<title>Dashboard - Laravel</title>', $appHtml);
        $this->assertStringNotContainsString('>Laravel<', $appHtml);
        $this->assertStringContainsString($emerald600, $appHtml);
        $this->assertStringNotContainsString($rose600, $appHtml);
        $this->assertStringContainsString("addEventListener('storage'", $appHtml);
        $this->assertStringContainsString("var SHARED_KEY = 'theme';", $appHtml);

        /** Step 3: Verify /backoffice renders "NusaERP Backoffice", uses distinct #E11D48 palette, and includes Dark Mode storage sync listener. */
        $this->flushSession();
        $backofficeResponse = $this->actingAs($superAdmin)
            ->get('/backoffice')
            ->assertOk();

        $backofficeHtml = (string) $backofficeResponse->getContent();
        $this->assertStringContainsString('NusaERP Backoffice', $backofficeHtml);
        $this->assertStringNotContainsString('>Laravel<', $backofficeHtml);
        $this->assertStringContainsString($rose600, $backofficeHtml);
        $this->assertStringNotContainsString($emerald600, $backofficeHtml);
        $this->assertStringContainsString("addEventListener('storage'", $backofficeHtml);
        $this->assertStringContainsString("var SHARED_KEY = 'theme';", $backofficeHtml);

        /** Step 4: Verify GET / and GET /harga render "NusaERP", Inter font, Filament Zinc dark surfaces (#09090B/#18181B), #059669 CSS custom properties, and Dark Mode storage sync. */
        foreach (['/', '/harga'] as $publicPath) {
            $publicHtml = (string) $this->get($publicPath)->assertOk()->getContent();

            $this->assertStringContainsString('NusaERP', $publicHtml);
            $this->assertStringContainsString('fonts.bunny.net/css?family=inter:400,500,600,700,800&display=swap', $publicHtml);
            $this->assertStringNotContainsString('Instrument Sans', $publicHtml);
            $this->assertStringContainsString('dark:bg-[#09090B]', $publicHtml);
            $this->assertStringContainsString('dark:bg-[#18181B]', $publicHtml);
            $this->assertStringNotContainsString('dark:bg-gray-950', $publicHtml);
            $this->assertStringNotContainsString('dark:bg-gray-900', $publicHtml);
            $this->assertStringContainsString('--platform-primary-hex: #059669;', $publicHtml);
            $this->assertStringContainsString("--color-blue-600: {$emerald600};", $publicHtml);
            $this->assertStringContainsString("--color-primary-600: {$emerald600};", $publicHtml);
            $this->assertStringContainsString("var SHARED_KEY = 'theme';", $publicHtml);
            $this->assertStringContainsString("addEventListener('storage'", $publicHtml);
        }

        /** Step 5: Verify Reset Warna Default action restores default colors (#2563EB & #D97706) and logs the reset action. */
        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(LandingCmsSettingsPage::class)
            ->call('resetDefaultColors')
            ->assertSet('data.app_primary_color', PlatformBrandingService::DEFAULT_APP_PRIMARY_COLOR)
            ->assertSet('data.backoffice_primary_color', PlatformBrandingService::DEFAULT_BACKOFFICE_PRIMARY_COLOR);

        $resetSettings = LandingSiteSetting::current()->refresh();
        $this->assertSame('#2563EB', $resetSettings->app_primary_color);
        $this->assertSame('#D97706', $resetSettings->backoffice_primary_color);
        $this->assertTrue(
            PlatformAuditLog::query()->where('action', 'landing_settings.colors_reset')->exists(),
        );
    }
}
