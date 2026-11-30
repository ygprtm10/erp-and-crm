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
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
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
            ->colors([
                'primary' => Color::Blue,
            ])
            ->viteTheme('resources/css/filament/app/theme.css')
            ->navigation(false)
            ->topbar(false)
            ->maxContentWidth(Width::Full)
            ->pages([
                PosCashierPage::class,
            ])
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
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}

