<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament;

use App\Models\Company;
use App\Models\User;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Transaction\Filament\Pages\PosCashierPage;

/**
 * Filament 5 plugin that registers Transaction resources, widgets, and the cross-panel POS navigation link.
 */
class TransactionPlugin implements Plugin
{
    /**
     * Resolve a new instance of the Transaction Filament plugin.
     */
    public static function make(): static
    {
        return app(static::class);
    }

    /**
     * Return the unique plugin identifier.
     */
    public function getId(): string
    {
        return 'transaction';
    }

    /**
     * Discover Transaction resources/widgets and register a navigation link to the dedicated POS panel.
     */
    public function register(Panel $panel): void
    {
        $panel
            ->discoverResources(
                in: base_path('modules/Transaction/Filament/Resources'),
                for: 'Modules\\Transaction\\Filament\\Resources',
            )
            ->discoverWidgets(
                in: base_path('modules/Transaction/Filament/Widgets'),
                for: 'Modules\\Transaction\\Filament\\Widgets',
            )
            ->navigationItems([
                NavigationItem::make('Buka Kasir POS')
                    ->group('Kasir POS')
                    ->icon(Heroicon::OutlinedComputerDesktop)
                    ->sort(1)
                    ->visible(static function (): bool {
                        $tenant = Filament::getTenant();
                        $user = Auth::user();

                        return $tenant instanceof Company
                            && $user instanceof User
                            && $tenant->hasActiveModule('pos')
                            && $user->hasCompanyPermission($tenant, CompanyPermission::AccessPos);
                    })
                    ->url(static function (): string {
                        $tenant = Filament::getTenant();

                        return $tenant instanceof Company
                            ? PosCashierPage::getUrl(panel: 'pos', tenant: $tenant)
                            : '#';
                    }),
            ]);
    }

    /**
     * Execute runtime boot hooks when the Filament panel is active.
     */
    public function boot(Panel $panel): void
    {
        /** Add Transaction panel runtime hooks here when required. */
    }
}
