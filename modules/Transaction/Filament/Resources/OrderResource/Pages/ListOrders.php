<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\OrderResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Transaction\Filament\Resources\OrderResource;

/**
 * Lists unified tenant transaction orders with channel, status, and date filters.
 */
class ListOrders extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = OrderResource::class;

    /**
     * Expose the Create invoice/order header action for all tenants.
     *
     * @return array<int, CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Buat Tagihan / Pesanan'),
        ];
    }
}
