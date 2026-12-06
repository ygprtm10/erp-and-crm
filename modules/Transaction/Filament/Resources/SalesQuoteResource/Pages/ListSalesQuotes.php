<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\SalesQuoteResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Transaction\Filament\Resources\SalesQuoteResource;

/**
 * Lists tenant sales quotations with create action.
 */
class ListSalesQuotes extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = SalesQuoteResource::class;

    /**
     * Expose the create SalesQuote action in the list header.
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

