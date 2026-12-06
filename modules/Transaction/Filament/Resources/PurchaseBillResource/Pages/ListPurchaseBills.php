<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\PurchaseBillResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Transaction\Filament\Resources\PurchaseBillResource;

/**
 * Lists tenant Accounts Payable Purchase Bills with create header action.
 */
class ListPurchaseBills extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = PurchaseBillResource::class;

    /**
     * Expose the create PurchaseBill action in the list header.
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

