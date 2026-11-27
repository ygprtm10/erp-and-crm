<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Resources\KpiEvaluationResource\Pages;

use Filament\Resources\Pages\ListRecords;
use Modules\Kpi\Filament\Resources\KpiEvaluationResource;

/**
 * Lists employee KPI evaluations for the active tenant company.
 */
class ListKpiEvaluations extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = KpiEvaluationResource::class;
}

