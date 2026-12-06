<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\SalesQuoteResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Modules\Transaction\Filament\Resources\SalesQuoteResource;

/**
 * Displays read-only details of a SalesQuote along with send, reject, and conversion header actions.
 */
class ViewSalesQuote extends ViewRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = SalesQuoteResource::class;

    /**
     * Expose edit and workflow actions in the detail page header.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()
                ->visible(fn (): bool => SalesQuoteResource::canEdit($this->getRecord())),
            ...SalesQuoteResource::getWorkflowActions(),
        ];
    }
}

