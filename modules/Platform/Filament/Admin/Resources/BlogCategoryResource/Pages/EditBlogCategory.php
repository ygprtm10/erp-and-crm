<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\BlogCategoryResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Platform\Filament\Admin\Resources\BlogCategoryResource;

/**
 * Edit page for blog categories.
 */
class EditBlogCategory extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = BlogCategoryResource::class;

    /**
     * Provide header actions for EditBlogCategory.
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

