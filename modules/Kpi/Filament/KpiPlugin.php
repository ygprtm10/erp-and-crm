<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;

/**
 * Filament 5 plugin that registers all KPI & Performance resources, pages, and widgets.
 */
class KpiPlugin implements Plugin
{
    /**
     * Resolve a new instance of the KPI Filament plugin.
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
        return 'kpi';
    }

    /**
     * Discover and register KPI UI components on the given Filament panel.
     */
    public function register(Panel $panel): void
    {
        $panel
            ->discoverResources(
                in: base_path('modules/Kpi/Filament/Resources'),
                for: 'Modules\\Kpi\\Filament\\Resources',
            )
            ->discoverPages(
                in: base_path('modules/Kpi/Filament/Pages'),
                for: 'Modules\\Kpi\\Filament\\Pages',
            )
            ->discoverWidgets(
                in: base_path('modules/Kpi/Filament/Widgets'),
                for: 'Modules\\Kpi\\Filament\\Widgets',
            );
    }

    /**
     * Execute runtime boot hooks when the Filament panel is active.
     */
    public function boot(Panel $panel): void
    {
        /** Add KPI panel runtime hooks here when required. */
    }
}

