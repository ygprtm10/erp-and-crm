<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Widgets;

use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Filament\Admin\Resources\CompanyResource;
use Modules\Platform\Filament\Admin\Resources\SubscriptionInvoiceResource;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasSubscription;
use Modules\Platform\Services\SaasCatalogPricingService;
use Modules\Platform\Services\SaasSubscriptionExportService;

/**
 * Displays the latest SaaS subscription invoices across all companies with quick navigation links on /backoffice Dashboard.
 */
class BackofficeRecentActivityWidget extends TableWidget
{
    /**
     * Render full-width below the two analytics charts.
     */
    protected static ?int $sort = 4;

    /**
     * Render immediately on initial Dashboard load without lazy skeleton delay.
     */
    protected static bool $isLazy = false;

    /**
     * Span all columns on the Dashboard grid.
     *
     * @var int|string|array<string, int|null>
     */
    protected int|string|array $columnSpan = 'full';

    /**
     * Configure the recent SaaS subscription activity table.
     */
    public function table(Table $table): Table
    {
        $moduleNamesById = SaasModule::query()->pluck('name', 'id');
        $exportService = app(SaasSubscriptionExportService::class);
        $pricingService = app(SaasCatalogPricingService::class);

        return $table
            ->heading('Transaksi Langganan Terbaru')
            ->description('8 tagihan langganan SUB-... terakhir di seluruh perusahaan tenant.')
            ->query(
                SaasSubscription::query()
                    ->withoutGlobalScope('company')
                    ->with(['company', 'bundle', 'promoCode'])
                    ->latest('created_at')
                    ->latest('id')
                    ->limit(8),
            )
            ->paginated(false)
            ->columns([
                TextColumn::make('order_number')
                    ->label('No. Tagihan')
                    ->fontFamily('mono')
                    ->weight('semibold'),
                TextColumn::make('company.name')
                    ->label('Perusahaan')
                    ->placeholder('-'),
                TextColumn::make('item_label')
                    ->label('Paket / Modul')
                    ->state(static fn (SaasSubscription $record): string => $exportService->resolveItemLabel($record, $moduleNamesById)),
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
                TextColumn::make('created_at')
                    ->label('Tanggal')
                    ->dateTime('d M Y H:i'),
            ])
            ->recordActions([
                Action::make('viewCompany')
                    ->label('Perusahaan')
                    ->icon(Heroicon::OutlinedBuildingOffice2)
                    ->color('gray')
                    ->url(static fn (SaasSubscription $record): ?string => $record->company !== null
                        ? CompanyResource::getUrl('view', ['record' => $record->company], panel: 'admin')
                        : null)
                    ->visible(static fn (SaasSubscription $record): bool => $record->company !== null),
            ])
            ->headerActions([
                Action::make('viewAllInvoices')
                    ->label('Lihat Semua Pembayaran')
                    ->icon(Heroicon::OutlinedArrowRight)
                    ->color('primary')
                    ->url(static fn (): string => SubscriptionInvoiceResource::getUrl('index', panel: 'admin')),
            ]);
    }
}
