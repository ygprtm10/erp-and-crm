<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Resources\KpiPeriodResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Kpi\Filament\Resources\KpiPeriodResource;

/**
 * Creates a new KPI evaluation period for the active tenant company.
 */
class CreateKpiPeriod extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = KpiPeriodResource::class;
}

