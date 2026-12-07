<?php

declare(strict_types=1);

namespace App\Providers\Filament;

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
use Modules\Transaction\Livewire\PublicOrderPaymentPage;

/**
 * Configures the guest-accessible, sidebar-free Filament 5 payment panel at /pay/{companySlug}/{orderNumber}.
 */
class PayPanelProvider extends PanelProvider
{
    /**
     * Build the public customer payment portal panel configuration without login or tenancy redirects.
     */
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('pay')
            ->path('pay')
            ->brandName(static fn (): string => app(PlatformBrandingService::class)->getPanelBrandName(PlatformBrandingService::SCOPE_APP))
            ->darkMode(true)
            ->colors(static fn (): array => [
                'primary' => app(PlatformBrandingService::class)->getFilamentPrimaryPalette(PlatformBrandingService::SCOPE_APP),
            ])
            ->viteTheme('resources/css/filament/app/theme.css')
            ->navigation(false)
            ->topbar(false)
            ->maxContentWidth(Width::FiveExtraLarge)
            ->pages([
                PublicOrderPaymentPage::class,
            ])
            ->renderHook(
                PanelsRenderHook::SCRIPTS_AFTER,
                static fn (): View => view('platform::filament.theme-sync-script'),
            )
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                ApplyPlatformPanelTheme::class.':'.PlatformBrandingService::SCOPE_APP,
            ]);
    }
}

