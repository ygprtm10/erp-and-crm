<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Concerns;

use App\Concerns\ChecksTenantAccess;
use App\Models\Company;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Modules\Platform\Enums\CompanyPermission;

/**
 * Restricts Filament resource or page access based on the authenticated user's tenant CompanyRole permissions.
 */
trait RequiresCompanyPermission
{
    use ChecksTenantAccess;

    /**
     * Return the CompanyPermission required to access this Filament resource or page.
     */
    abstract public static function requiredCompanyPermission(): CompanyPermission;

    /**
     * Determine whether the authenticated user holds the required CompanyPermission for the active tenant.
     */
    public static function passesCompanyPermission(): bool
    {
        $tenant = Filament::getTenant();
        $user = Auth::user();

        if (! $tenant instanceof Company || ! $user instanceof User) {
            return false;
        }

        return $user->hasCompanyPermission($tenant, static::requiredCompanyPermission());
    }
}

