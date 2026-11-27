<?php

declare(strict_types=1);

namespace Modules\Membership\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;

/**
 * Filament 5 plugin that registers all Membership & Gym resources, pages, and widgets.
 */
class MembershipPlugin implements Plugin
{
    /**
     * Resolve a new instance of the Membership Filament plugin.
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
        return 'membership';
    }

    /**
     * Discover and register Membership UI components on the given Filament panel.
     */
    public function register(Panel $panel): void
    {
        $panel
            ->discoverResources(
                in: base_path('modules/Membership/Filament/Resources'),
                for: 'Modules\\Membership\\Filament\\Resources',
            )
            ->discoverPages(
                in: base_path('modules/Membership/Filament/Pages'),
                for: 'Modules\\Membership\\Filament\\Pages',
            )
            ->discoverWidgets(
                in: base_path('modules/Membership/Filament/Widgets'),
                for: 'Modules\\Membership\\Filament\\Widgets',
            );
    }

    /**
     * Execute runtime boot hooks when the Filament panel is active.
     */
    public function boot(Panel $panel): void
    {
        /** Add Membership panel runtime hooks here when required. */
    }
}

