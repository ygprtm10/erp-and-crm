<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Resources\KpiBonusTierResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Kpi\Filament\Resources\KpiBonusTierResource;

/**
 * Creates a new KPI bonus tier record for the active tenant company.
 */
class CreateKpiBonusTier extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = KpiBonusTierResource::class;
}

