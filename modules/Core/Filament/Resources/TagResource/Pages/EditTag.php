<?php

declare(strict_types=1);

namespace Modules\Core\Filament\Resources\TagResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Core\Filament\Resources\TagResource;

/**
 * Handles editing of a tenant-scoped Tag / Division record.
 */
class EditTag extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = TagResource::class;

    /**
     * Expose delete action in the edit page header.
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

