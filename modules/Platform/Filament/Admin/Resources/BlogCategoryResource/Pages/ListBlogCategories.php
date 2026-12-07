<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\BlogCategoryResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Platform\Filament\Admin\Resources\BlogCategoryResource;

/**
 * List page for blog categories.
 */
class ListBlogCategories extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = BlogCategoryResource::class;

    /**
     * Provide header actions for ListBlogCategories.
     *
     * @return array<int, CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Tambah Kategori Blog'),
        ];
    }
}

