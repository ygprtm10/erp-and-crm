<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\HelpCategoryResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Platform\Filament\Admin\Resources\HelpCategoryResource;

/**
 * List page for Help Center categories.
 */
class ListHelpCategories extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = HelpCategoryResource::class;

    /**
     * Provide header actions for ListHelpCategories.
     *
     * @return array<int, CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Tambah Kategori Bantuan'),
        ];
    }
}

