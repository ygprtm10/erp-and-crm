<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\CompanyResource\RelationManagers;

use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasSubscription;
use Modules\Platform\Services\SaasCatalogPricingService;
use Modules\Platform\Services\SaasSubscriptionExportService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Displays all SUB-... SaaS subscription invoices belonging to a specific Company on ViewCompany.
 */
class SubscriptionInvoicesRelationManager extends RelationManager
{
    /**
     * The Eloquent relationship name on the parent Company model.
     */
    protected static string $relationship = 'subscriptions';

    /**
     * The heading displayed above the subscription invoices table.
     */
    protected static ?string $title = 'Riwayat Pembayaran Langganan (SUB-...)';

    /**
     * Configure the company subscription invoice history table with PDF receipt download.
     */
    public function table(Table $table): Table
    {
        $moduleNamesById = SaasModule::query()->pluck('name', 'id');
        $exportService = app(SaasSubscriptionExportService::class);
        $pricingService = app(SaasCatalogPricingService::class);

        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query
                ->withoutGlobalScope('company')
                ->with(['bundle', 'promoCode'])
                ->latest('created_at')
                ->latest('id'))
            ->columns([
                TextColumn::make('order_number')
                    ->label('No. Tagihan')
                    ->fontFamily('mono')
                    ->weight('semibold')
                    ->searchable(),
                TextColumn::make('item_label')
                    ->label('Paket / Modul')
                    ->state(static fn (SaasSubscription $record): string => $exportService->resolveItemLabel($record, $moduleNamesById)),
                TextColumn::make('cycle_label')
                    ->label('Siklus')
                    ->state(static fn (SaasSubscription $record): string => $exportService->resolveCycleLabel($record)),
                TextColumn::make('promo_code_snapshot')
                    ->label('Kode Promo')
                    ->badge()
                    ->color('success')
                    ->placeholder('-'),
                TextColumn::make('amount')
                    ->label('Total Bayar')
                    ->alignEnd()
                    ->extraCellAttributes(['class' => 'tabular-nums font-semibold'])
                    ->state(static fn (SaasSubscription $record): string => $pricingService->formatRupiah((string) $record->amount)),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (SubscriptionStatus $state): string => $exportService->resolveStatusLabel($state))
                    ->color(static fn (SubscriptionStatus $state): string => match ($state) {
                        SubscriptionStatus::Paid => 'success',
                        SubscriptionStatus::Pending => 'warning',
                        SubscriptionStatus::Cancelled => 'gray',
                        SubscriptionStatus::Expired, SubscriptionStatus::Failed => 'danger',
                    }),
                TextColumn::make('paid_at')
                    ->label('Tanggal Lunas')
                    ->dateTime('d M Y H:i')
                    ->placeholder('-'),
            ])
            ->recordActions([
                Action::make('downloadReceipt')
                    ->label('Kwitansi PDF')
                    ->icon(Heroicon::OutlinedDocumentArrowDown)
                    ->color('gray')
                    ->action(static fn (SaasSubscription $record): StreamedResponse => app(SaasSubscriptionExportService::class)->downloadReceiptPdf($record)),
            ]);
    }
}
