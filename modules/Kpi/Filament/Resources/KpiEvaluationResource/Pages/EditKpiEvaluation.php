<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Resources\KpiEvaluationResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Livewire\Attributes\On;
use Modules\Kpi\Filament\Resources\KpiEvaluationResource;

/**
 * Edits KPI evaluation metadata and line items while respecting locked/payroll immutability.
 */
class EditKpiEvaluation extends EditRecord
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
     * Expose view and KPI workflow actions in the edit page header.
     *
     * @return array<int, Action|ViewAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            ...KpiEvaluationResource::getWorkflowActions(),
        ];
    }
}

