<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\SalesReturnResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Transaction\Filament\Resources\SalesReturnResource;

/**
 * Lists tenant Sales Return records.
 */
class ListSalesReturns extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = SalesReturnResource::class;

    /**
     * Expose the create Sales Return header action.
     *
     * @return array<int, CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Buat Retur Penjualan'),
        ];
    }
}

