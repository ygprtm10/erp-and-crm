<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Models\Company;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Modules\Accounting\Filament\AccountingPlugin;
use Modules\Core\Filament\CorePlugin;
use Modules\Platform\Filament\Pages\Auth\RegisterUserPage;
use Modules\Platform\Filament\Pages\Dashboard;
use Modules\Platform\Filament\Pages\Tenancy\RegisterCompanyPage;
use Modules\Platform\Filament\PlatformTenantPlugin;
use Modules\Platform\Http\Middleware\ApplyPlatformPanelTheme;
use Modules\Platform\Services\PlatformBrandingService;
use Modules\Transaction\Filament\TransactionPlugin;

/**
 * Configures the multi-tenant Kledo-aligned Filament 5 application panel at /app/{company:slug}.
 */
class AppPanelProvider extends PanelProvider
{
    /**
     * Build the multi-tenant Filament panel configuration.
     */
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('app')
            ->path('app')
            ->login()
            ->registration(RegisterUserPage::class)
            ->emailVerification()
            ->tenant(Company::class, slugAttribute: 'slug')
            ->tenantRegistration(RegisterCompanyPage::class)
            ->brandName(static fn (): string => app(PlatformBrandingService::class)->getPanelBrandName(PlatformBrandingService::SCOPE_APP))
            ->darkMode(true)
            ->colors(static fn (): array => [
                'primary' => app(PlatformBrandingService::class)->getFilamentPrimaryPalette(PlatformBrandingService::SCOPE_APP),
            ])
            ->navigationGroups([
                NavigationGroup::make('Penjualan'),
                NavigationGroup::make('Pembelian'),
                NavigationGroup::make('Kasir POS'),
                NavigationGroup::make('Biaya'),
                NavigationGroup::make('Kas & Bank'),
                NavigationGroup::make('Produk & Inventori'),
                NavigationGroup::make('Kontak'),
                NavigationGroup::make('Akuntansi & Laporan'),
                NavigationGroup::make('Langganan & Pengaturan'),
            ])
            ->viteTheme('resources/css/filament/app/theme.css')
            ->discoverResources(
                in: app_path('Filament/App/Resources'),
                for: 'App\\Filament\\App\\Resources',
            )
            ->discoverPages(
                in: app_path('Filament/App/Pages'),
                for: 'App\\Filament\\App\\Pages',
            )
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(
                in: app_path('Filament/App/Widgets'),
                for: 'App\\Filament\\App\\Widgets',
            )
            ->widgets([])
            ->plugins([
                PlatformTenantPlugin::make(),
                CorePlugin::make(),
                AccountingPlugin::make(),
                TransactionPlugin::make(),
            ])
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                static function (): View {
                    $tenant = Filament::getTenant();
                    $user = Auth::user();
                    $role = ($tenant instanceof Company && $user instanceof User)
                        ? $user->roleForCompany($tenant)
                        : null;

                    return view('filament.app.topbar-role-badge', [
                        'roleLabel' => $role?->label(),
                        'roleColor' => $role?->color() ?? 'gray',
                    ]);
                },
            )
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
