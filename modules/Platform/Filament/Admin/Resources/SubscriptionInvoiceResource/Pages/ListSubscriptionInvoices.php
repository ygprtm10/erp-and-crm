<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\SubscriptionInvoiceResource\Pages;

use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Modules\Platform\Filament\Admin\Resources\SubscriptionInvoiceResource;
use Modules\Platform\Services\SaasSubscriptionExportService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Lists all SaaS subscription invoices with filtered OpenSpout Excel (.xlsx) revenue export.
 */
class ListSubscriptionInvoices extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = SubscriptionInvoiceResource::class;

    /**
     * Provide the Excel revenue report export action honoring active table filters.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportRevenueExcel')
                ->label('Export Laporan Pendapatan (.xlsx)')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('success')
                ->action(function (): StreamedResponse {
                    return app(SaasSubscriptionExportService::class)->exportRevenueExcel(
                        $this->getFilteredTableQuery(),
                    );
                }),
        ];
    }
}
