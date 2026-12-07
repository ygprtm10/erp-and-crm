<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\PlatformUserResource\Pages;

use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Modules\Platform\Filament\Admin\Resources\PlatformUserResource;

/**
 * Displays complete user profile, companies, active plans, and related subscription invoices in /backoffice.
 */
class ViewPlatformUser extends ViewRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = PlatformUserResource::class;

    /**
     * Provide the manual email verification header action when the user is unverified.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            PlatformUserResource::makeManualVerifyEmailAction(),
        ];
    }
}
