<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\ClientLogoResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Platform\Filament\Admin\Resources\ClientLogoResource;

/**
 * Create page for adding a client logo.
 */
class CreateClientLogo extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = ClientLogoResource::class;
}

