<?php

declare(strict_types=1);

namespace Modules\Core\Filament\Resources\StockAdjustmentResource\Pages;

use Filament\Resources\Pages\ViewRecord;
use Modules\Core\Filament\Resources\StockAdjustmentResource;

/**
 * Displays read-only details and line items of a posted Stock Adjustment.
 */
class ViewStockAdjustment extends ViewRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = StockAdjustmentResource::class;
}

