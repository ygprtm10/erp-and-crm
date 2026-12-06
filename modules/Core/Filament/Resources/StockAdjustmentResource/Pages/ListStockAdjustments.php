<?php

declare(strict_types=1);

namespace Modules\Core\Filament\Resources\StockAdjustmentResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Core\Filament\Resources\StockAdjustmentResource;

/**
 * Lists tenant Stock Opname and Inventory Adjustment records.
 */
class ListStockAdjustments extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = StockAdjustmentResource::class;

    /**
     * Expose the create Stock Adjustment header action.
     *
     * @return array<int, CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Buat Penyesuaian Stok'),
        ];
    }
}

