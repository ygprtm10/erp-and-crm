<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Models\Company;
use Filament\Facades\Filament;

/**
 * Restricts Filament resource or page access based on active tenant module subscriptions.
 */
trait RequiresModule
{
    use ChecksTenantAccess;

    /**
     * Return the module slug required to access this Filament component.
     */
    abstract public static function requiredModuleSlug(): string;

    /**
     * Determine whether the active tenant company holds an active subscription for the required module.
     */
    public static function passesModuleAccess(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company && $tenant->hasActiveModule(static::requiredModuleSlug());
    }
}
