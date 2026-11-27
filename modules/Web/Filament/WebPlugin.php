<?php

declare(strict_types=1);

namespace Modules\Web\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;

/**
 * Filament 5 plugin registering Web storefront, KDS, and Laundry operational UI components.
 */
class WebPlugin implements Plugin
{
    /**
     * Resolve a new instance of the Web Filament plugin.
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
        return 'web';
    }

    /**
     * Discover and register Web resources and pages on the given Filament panel.
     */
    public function register(Panel $panel): void
    {
        $panel
            ->discoverResources(
                in: base_path('modules/Web/Filament/Resources'),
                for: 'Modules\\Web\\Filament\\Resources',
            )
            ->discoverPages(
                in: base_path('modules/Web/Filament/Pages'),
                for: 'Modules\\Web\\Filament\\Pages',
            );
    }

    /**
     * Execute runtime boot hooks when the Filament panel is active.
     */
    public function boot(Panel $panel): void
    {
        /** Add Web panel runtime hooks here if needed. */
    }
}

