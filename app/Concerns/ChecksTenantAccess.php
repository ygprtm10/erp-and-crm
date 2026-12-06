<?php

declare(strict_types=1);

namespace App\Concerns;

/**
 * Composes tenant module-subscription and role-permission guards cleanly across Filament Resources and Pages without trait method collisions.
 */
trait ChecksTenantAccess
{
    /**
     * Evaluate all active module and company-permission guards attached to this Filament component.
     */
    protected static function passesTenantAccessGuards(): bool
    {
        if (method_exists(static::class, 'passesModuleAccess') && ! static::passesModuleAccess()) {
            return false;
        }

        if (method_exists(static::class, 'passesCompanyPermission') && ! static::passesCompanyPermission()) {
            return false;
        }

        return true;
    }

    /**
     * Enforce tenant module and RBAC permission guards on direct URL access and component authorization.
     */
    public static function canAccess(): bool
    {
        if (! static::passesTenantAccessGuards()) {
            return false;
        }

        return parent::canAccess();
    }

    /**
     * Enforce tenant module and RBAC permission guards for Resource listing authorization.
     */
    public static function canViewAny(): bool
    {
        if (! static::passesTenantAccessGuards()) {
            return false;
        }

        if (is_callable([parent::class, 'canViewAny'])) {
            return parent::canViewAny();
        }

        return true;
    }

    /**
     * Hide Filament sidebar navigation items whenever module or RBAC permission guards deny access.
     */
    public static function shouldRegisterNavigation(): bool
    {
        if (! static::passesTenantAccessGuards()) {
            return false;
        }

        return parent::shouldRegisterNavigation();
    }
}

