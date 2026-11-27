<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Resources\KpiIndicatorResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Kpi\Filament\Resources\KpiIndicatorResource;

/**
 * Edits an existing KPI indicator master record belonging to the active tenant company.
 */
class EditKpiIndicator extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = KpiIndicatorResource::class;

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

