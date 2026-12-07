<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Models\Company;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Modules\Platform\Http\Middleware\ApplyPlatformPanelTheme;
use Modules\Platform\Services\PlatformBrandingService;
use Modules\Transaction\Filament\Pages\PosCashierPage;

/**
 * Configures the dedicated full-width, sidebar-free Filament 5 POS panel at /pos/{company:slug}.
 */
class PosPanelProvider extends PanelProvider
{
    /**
     * Build the multi-tenant POS workspace panel configuration.
     */
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('pos')
            ->path('pos')
            ->login()
            ->tenant(Company::class, slugAttribute: 'slug')
            ->brandName(static fn (): string => app(PlatformBrandingService::class)->getPanelBrandName(PlatformBrandingService::SCOPE_APP))
            ->darkMode(true)
            ->colors(static fn (): array => [
                'primary' => app(PlatformBrandingService::class)->getFilamentPrimaryPalette(PlatformBrandingService::SCOPE_APP),
            ])
            ->viteTheme('resources/css/filament/app/theme.css')
            ->navigation(false)
            ->topbar(false)
            ->maxContentWidth(Width::Full)
            ->pages([
                PosCashierPage::class,
            ])
            ->renderHook(
                PanelsRenderHook::SCRIPTS_AFTER,
                static fn (): View => view('platform::filament.theme-sync-script'),
            )
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                ApplyPlatformPanelTheme::class.':'.PlatformBrandingService::SCOPE_APP,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}

