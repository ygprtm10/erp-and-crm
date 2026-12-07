<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\SubscriptionInvoiceResource\Pages;

use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Modules\Platform\Filament\Admin\Resources\SubscriptionInvoiceResource;

/**
 * Displays complete details of a SUB-... subscription invoice with PDF receipt download action.
 */
class ViewSubscriptionInvoice extends ViewRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = SubscriptionInvoiceResource::class;

    /**
     * Provide the PDF receipt download action in the header.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadReceiptPdf')
                ->label('Unduh Kwitansi PDF')
                ->icon(Heroicon::OutlinedDocumentArrowDown)
                ->color('primary')
                ->url(fn (): string => route('platform.backoffice.subscriptions.receipt-pdf', [
                    'subscriptionId' => $this->record->getKey(),
                ]))
                ->openUrlInNewTab(),
        ];
    }
}
