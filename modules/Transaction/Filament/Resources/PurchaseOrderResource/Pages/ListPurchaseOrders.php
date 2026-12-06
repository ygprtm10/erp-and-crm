<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\PurchaseOrderResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Transaction\Filament\Resources\PurchaseOrderResource;

/**
 * Lists tenant Purchase Orders with create header action.
 */
class ListPurchaseOrders extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = PurchaseOrderResource::class;

    /**
     * Expose the create PurchaseOrder action in the list header.
     *
     * @return array<int, CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}

