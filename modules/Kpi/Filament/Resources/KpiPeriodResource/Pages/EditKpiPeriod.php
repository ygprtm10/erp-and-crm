<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Resources\KpiPeriodResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Kpi\Filament\Resources\KpiPeriodResource;

/**
 * Edits an existing KPI evaluation period and exposes lifecycle actions.
 */
class EditKpiPeriod extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = KpiPeriodResource::class;

    /**
     * Expose lifecycle and delete actions in the edit page header.
     *
     * @return array<int, Action|DeleteAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            ...KpiPeriodResource::getWorkflowActions(),
            DeleteAction::make(),
        ];
    }
}

