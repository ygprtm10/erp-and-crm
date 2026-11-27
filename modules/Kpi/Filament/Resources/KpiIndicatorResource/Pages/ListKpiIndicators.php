<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Resources\KpiIndicatorResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Kpi\Filament\Resources\KpiIndicatorResource;

/**
 * Lists tenant-scoped master KPI indicators.
 */
class ListKpiIndicators extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = KpiIndicatorResource::class;

    /**
     * Expose the create indicator action in the page header.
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

