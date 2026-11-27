<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Resources\KpiBonusTierResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Kpi\Filament\Resources\KpiBonusTierResource;

/**
 * Edits an existing KPI bonus tier belonging to the active tenant company.
 */
class EditKpiBonusTier extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = KpiBonusTierResource::class;

    /**
     * Expose the delete action in the page header.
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

