<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Resources\KpiIndicatorResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Kpi\Filament\Resources\KpiIndicatorResource;

/**
 * Creates a new KPI indicator master record for the active tenant company.
 */
class CreateKpiIndicator extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = KpiIndicatorResource::class;
}

