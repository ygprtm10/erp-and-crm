<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\PurchaseReturnResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Transaction\Filament\Resources\PurchaseReturnResource;

/**
 * Lists tenant Purchase Return records.
 */
class ListPurchaseReturns extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = PurchaseReturnResource::class;

    /**
     * Expose the create Purchase Return header action.
     *
     * @return array<int, CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Buat Retur Pembelian'),
        ];
    }
}

