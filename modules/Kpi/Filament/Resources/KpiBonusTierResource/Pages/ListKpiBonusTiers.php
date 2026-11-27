<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Resources\KpiBonusTierResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Kpi\Filament\Resources\KpiBonusTierResource;

/**
 * Lists tenant-scoped KPI bonus tiers.
 */
class ListKpiBonusTiers extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = KpiBonusTierResource::class;

    /**
     * Expose the create bonus tier action in the page header.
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

