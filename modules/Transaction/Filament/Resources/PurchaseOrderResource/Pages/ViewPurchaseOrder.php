<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\PurchaseOrderResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Modules\Transaction\Filament\Resources\PurchaseOrderResource;

/**
 * Displays read-only PurchaseOrder details alongside conversion and status actions.
 */
class ViewPurchaseOrder extends ViewRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = PurchaseOrderResource::class;

    /**
     * Expose edit and workflow actions in the detail page header.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->visible(fn (): bool => PurchaseOrderResource::canEdit($this->getRecord())),
            ...PurchaseOrderResource::getWorkflowActions(),
        ];
    }
}

