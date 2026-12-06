<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\PurchaseBillResource\Pages;

use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Modules\Transaction\Filament\Resources\PurchaseBillResource;

/**
 * Displays read-only PurchaseBill details alongside AP payment history and settlement actions.
 */
class ViewPurchaseBill extends ViewRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = PurchaseBillResource::class;

    /**
     * Expose payment recording, tag update, and cancellation actions in the detail page header.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return PurchaseBillResource::getWorkflowActions();
    }
}

