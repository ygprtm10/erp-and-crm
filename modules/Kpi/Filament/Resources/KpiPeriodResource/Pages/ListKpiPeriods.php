<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Resources\KpiPeriodResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Kpi\Filament\Resources\KpiPeriodResource;

/**
 * Lists KPI evaluation cycles for the active tenant company.
 */
class ListKpiPeriods extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = KpiPeriodResource::class;

    /**
     * Expose the create period action in the page header.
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

