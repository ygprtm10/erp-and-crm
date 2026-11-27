<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Resources\KpiEvaluationResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Attributes\On;
use Modules\Kpi\Filament\Resources\KpiEvaluationResource;

/**
 * Displays KPI evaluation details, workflow actions, and editable/locked indicator line items.
 */
class ViewKpiEvaluation extends ViewRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = KpiEvaluationResource::class;

    /**
     * Refresh the parent evaluation record when line items are updated in the relation manager.
     */
    #[On('kpi-evaluation-updated')]
    public function refreshEvaluationRecord(): void
    {
        $this->record->refresh();
    }

    /**
     * Expose edit and KPI workflow actions in the detail page header.
     *
     * @return array<int, Action|EditAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            ...KpiEvaluationResource::getWorkflowActions(),
        ];
    }
}

