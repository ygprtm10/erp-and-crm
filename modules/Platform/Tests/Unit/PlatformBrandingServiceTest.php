<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Unit;

use Filament\Support\Colors\Color;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Modules\Platform\Models\LandingSiteSetting;
use Modules\Platform\Services\PlatformBrandingService;
use Tests\TestCase;

/**
 * Unit tests verifying PlatformBrandingService hex validation, cache invalidation, dual-scope palettes, and sanitized landing CSS output.
 */
class PlatformBrandingServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure hex color normalization accepts valid 6-digit hex strings and falls back safely for malformed or malicious input.
     */
    public function test_normalizes_valid_hex_colors_and_rejects_malformed_or_malicious_values(): void
    {
        $service = app(PlatformBrandingService::class);

        $this->assertSame('#059669', $service->normalizeHexColor(' #059669 ', '#2563EB'));
        $this->assertSame('#E11D48', $service->normalizeHexColor('  #e11d48', '#D97706'));
        $this->assertSame('#2563EB', $service->normalizeHexColor('#FFF', '#2563EB'));
        $this->assertSame('#2563EB', $service->normalizeHexColor('red; background:url(x)', '#2563EB'));
        $this->assertSame('#D97706', $service->normalizeHexColor(null, '#D97706'));
    }

    /**
     * Ensure PlatformBrandingService returns distinct App vs Backoffice palettes, builds sanitized CSS variables, and invalidates cache upon LandingSiteSetting save.
     */
    public function test_resolves_dual_palettes_generates_sanitized_css_and_invalidates_cache_on_model_update(): void
    {
        $service = app(PlatformBrandingService::class);
        $service->flushCache();

        /** Default fallback when no settings row exists yet. */
        $this->assertSame('NusaERP', $service->getBrandName());
        $this->assertSame('NusaERP Backoffice', $service->getPanelBrandName(PlatformBrandingService::SCOPE_BACKOFFICE));
        $this->assertSame('#2563EB', $service->getAppPrimaryColor());
        $this->assertSame('#D97706', $service->getBackofficePrimaryColor());

        /** Persist custom brand and dual primary colors and verify cache populates cleanly. */
        $settings = LandingSiteSetting::current();
        $settings->update([
            'brand_name' => 'NusaERP',
            'app_primary_color' => '#059669',
            'backoffice_primary_color' => '#E11D48',
        ]);

        $this->assertSame('#059669', $service->getAppPrimaryColor());
        $this->assertSame('#E11D48', $service->getBackofficePrimaryColor());
        $this->assertTrue(Cache::has(PlatformBrandingService::CACHE_KEY));

        $appPalette = $service->getFilamentPrimaryPalette(PlatformBrandingService::SCOPE_APP);
        $backofficePalette = $service->getFilamentPrimaryPalette(PlatformBrandingService::SCOPE_BACKOFFICE);

        $this->assertSame(Color::hex('#059669'), $appPalette);
        $this->assertSame(Color::hex('#E11D48'), $backofficePalette);
        $this->assertNotSame($appPalette[600], $backofficePalette[600]);

        $css = $service->getLandingCssVariables();
        $this->assertStringContainsString(':root {', $css);
        $this->assertStringContainsString('--platform-primary-hex: #059669;', $css);
        $this->assertStringContainsString("--primary-600: {$appPalette[600]};", $css);
        $this->assertStringContainsString("--color-primary-600: {$appPalette[600]};", $css);
        $this->assertStringContainsString("--color-blue-600: {$appPalette[600]};", $css);

        /** Updating the model must automatically clear platform.branding.v1 cache via ClearsLandingCmsCache. */
        $settings->update([
            'brand_name' => 'NusaCloud ERP',
            'app_primary_color' => '#0D9488',
        ]);

        $this->assertSame('NusaCloud ERP', $service->getBrandName());
        $this->assertSame('NusaCloud ERP Backoffice', $service->getPanelBrandName(PlatformBrandingService::SCOPE_BACKOFFICE));
        $this->assertSame('#0D9488', $service->getAppPrimaryColor());
    }
}
