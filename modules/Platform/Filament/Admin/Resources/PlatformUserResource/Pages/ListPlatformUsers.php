<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\PlatformUserResource\Pages;

use Filament\Resources\Pages\ListRecords;
use Modules\Platform\Filament\Admin\Resources\PlatformUserResource;

/**
 * Lists all registered non-super-admin users in /backoffice.
 */
class ListPlatformUsers extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = PlatformUserResource::class;
}
