<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Modules\Platform\Filament\PlatformAdminPlugin;
use Modules\Platform\Http\Middleware\ApplyPlatformPanelTheme;
use Modules\Platform\Services\PlatformBrandingService;

/**
 * Configures the Super Admin Filament 5 panel at /backoffice without multi-tenancy.
 */
class AdminPanelProvider extends PanelProvider
{
    /**
     * Build the Super Admin Filament panel configuration.
     */
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('admin')
            ->path('backoffice')
            ->login()
            ->brandName(static fn (): string => app(PlatformBrandingService::class)->getPanelBrandName(PlatformBrandingService::SCOPE_BACKOFFICE))
            ->darkMode(true)
            ->colors(static fn (): array => [
                'primary' => app(PlatformBrandingService::class)->getFilamentPrimaryPalette(PlatformBrandingService::SCOPE_BACKOFFICE),
            ])
            ->navigationGroups([
                'Katalog & Promo',
                'Pelanggan & Pendapatan',
                'Sistem & Monitoring',
                'Website & CMS',
            ])
            ->discoverResources(
                in: app_path('Filament/Admin/Resources'),
                for: 'App\\Filament\\Admin\\Resources',
            )
            ->discoverPages(
                in: app_path('Filament/Admin/Pages'),
                for: 'App\\Filament\\Admin\\Pages',
            )
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(
                in: app_path('Filament/Admin/Widgets'),
                for: 'App\\Filament\\Admin\\Widgets',
            )
            ->widgets([
                AccountWidget::class,
            ])
            ->plugins([
                PlatformAdminPlugin::make(),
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
                ApplyPlatformPanelTheme::class.':'.PlatformBrandingService::SCOPE_BACKOFFICE,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
