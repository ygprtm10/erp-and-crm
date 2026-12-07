<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\HelpCategoryResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Platform\Filament\Admin\Resources\HelpCategoryResource;

/**
 * Edit page for Help Center categories.
 */
class EditHelpCategory extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = HelpCategoryResource::class;

    /**
     * Provide header actions for EditHelpCategory.
     *
     * @return array<int, DeleteAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}

