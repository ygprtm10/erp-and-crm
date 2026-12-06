<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\RecurringInvoiceResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Modules\Transaction\Filament\Resources\RecurringInvoiceResource;

/**
 * Displays read-only recurring invoice schedule details alongside generated order history and actions.
 */
class ViewRecurringInvoice extends ViewRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = RecurringInvoiceResource::class;

    /**
     * Expose edit and schedule workflow actions in the detail page header.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            ...RecurringInvoiceResource::getWorkflowActions(),
        ];
    }
}

