<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\HelpCategoryResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Platform\Filament\Admin\Resources\HelpCategoryResource;

/**
 * Create page for Help Center categories.
 */
class CreateHelpCategory extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = HelpCategoryResource::class;
}

