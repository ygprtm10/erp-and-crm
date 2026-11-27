<?php

declare(strict_types=1);

namespace Modules\Web\Filament\Resources\LaundryStageTemplateResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Web\Filament\Resources\LaundryStageTemplateResource;

/**
 * Create page for a tenant laundry workflow stage template.
 */
class CreateLaundryStageTemplate extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = LaundryStageTemplateResource::class;
}

