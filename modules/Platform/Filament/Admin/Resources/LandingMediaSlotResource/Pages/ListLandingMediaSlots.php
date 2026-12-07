<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\LandingMediaSlotResource\Pages;

use Filament\Resources\Pages\ListRecords;
use Modules\Platform\Filament\Admin\Resources\LandingMediaSlotResource;

/**
 * List page for managed public website media slots.
 */
class ListLandingMediaSlots extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = LandingMediaSlotResource::class;
}

