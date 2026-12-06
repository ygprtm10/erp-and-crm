<?php

declare(strict_types=1);

namespace Modules\Core\Filament\Resources\TagResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Core\Filament\Resources\TagResource;

/**
 * Lists tenant-scoped tags/divisions with quick creation action.
 */
class ListTags extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = TagResource::class;

    /**
     * Expose the create Tag action in the list header.
     *
     * @return array<int, CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}

