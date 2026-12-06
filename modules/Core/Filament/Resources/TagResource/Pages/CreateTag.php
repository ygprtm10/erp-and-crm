<?php

declare(strict_types=1);

namespace Modules\Core\Filament\Resources\TagResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Core\Filament\Resources\TagResource;

/**
 * Handles creation of a tenant-scoped Tag / Division record.
 */
class CreateTag extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = TagResource::class;
}

