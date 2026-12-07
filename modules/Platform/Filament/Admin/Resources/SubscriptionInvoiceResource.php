<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources;

use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Filament\Admin\Resources\SubscriptionInvoiceResource\Pages\ListSubscriptionInvoices;
use Modules\Platform\Filament\Admin\Resources\SubscriptionInvoiceResource\Pages\ViewSubscriptionInvoice;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasSubscription;
use Modules\Platform\Services\SaasCatalogPricingService;
use Modules\Platform\Services\SaasMidtransWebhookService;
use Modules\Platform\Services\SaasSubscriptionExportService;
use UnitEnum;

/**
 * Super Admin resource for inspecting all SUB-... SaaS subscription payments, syncing Midtrans status, downloading PDF receipts, and exporting .xlsx revenue reports.
 */
class SubscriptionInvoiceResource extends Resource
{
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = SaasSubscription::class;

    /**
     * Explicit URL slug for /backoffice/subscription-invoices.
     */
    protected static ?string $slug = 'subscription-invoices';

    /**
     * Disable tenant scoping on the non-tenant Super Admin panel.
     */
    protected static bool $isScopedToTenant = false;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Pelanggan & Pendapatan';

    /**
     * The Indonesian navigation label shown in /backoffice.
     */
    protected static ?string $navigationLabel = 'Pembayaran & Pendapatan';

    /**
     * The singular model label.
     */
    protected static ?string $modelLabel = 'Tagihan Langganan';

    /**
     * The plural model label.
     */
    protected static ?string $pluralModelLabel = 'Pembayaran & Pendapatan';

    /**
     * Sort order inside Pelanggan & Pendapatan.
     */
    protected static ?int $navigationSort = 3;

    /**
     * Disallow manual invoice creation outside the Midtrans checkout flow.
     */
    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Query all SUB-... invoices across every company without tenant global scoping.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withoutGlobalScope('company')
            ->with(['company', 'bundle', 'promoCode']);
    }

    /**
     * Define the detailed invoice infolist displayed on ViewSubscriptionInvoice.
     */
    public static function infolist(Schema $schema): Schema
    {
        $moduleNamesById = SaasModule::query()->pluck('name', 'id');
        $exportService = app(SaasSubscriptionExportService::class);
        $pricingService = app(SaasCatalogPricingService::class);

        return $schema
            ->components([
                Section::make('Detail Tagihan Langganan (SUB-...)')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('order_number')
                            ->label('No. Tagihan')
                            ->fontFamily('mono')
                            ->copyable(),
                        TextEntry::make('company.name')
                            ->label('Perusahaan'),
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->formatStateUsing(static fn (SubscriptionStatus $state): string => $exportService->resolveStatusLabel($state))
                            ->color(static fn (SubscriptionStatus $state): string => match ($state) {
                                SubscriptionStatus::Paid => 'success',
                                SubscriptionStatus::Pending => 'warning',
                                SubscriptionStatus::Cancelled => 'gray',
                                SubscriptionStatus::Expired, SubscriptionStatus::Failed => 'danger',
                            }),
                        TextEntry::make('item_label')
                            ->label('Paket / Modul')
                            ->state(static fn (SaasSubscription $record): string => $exportService->resolveItemLabel($record, $moduleNamesById)),
                        TextEntry::make('cycle_label')
                            ->label('Siklus')
                            ->state(static fn (SaasSubscription $record): string => $exportService->resolveCycleLabel($record)),
                        TextEntry::make('payment_method')
                            ->label('Metode Pembayaran')
                            ->state(static fn (SaasSubscription $record): string => $exportService->resolvePaymentChannelLabel($record)),
                    ]),

                Section::make('Rincian Harga & Potongan Promo')
                    ->columns(4)
                    ->schema([
                        TextEntry::make('base_amount')
                            ->label('Harga Dasar')
                            ->state(static fn (SaasSubscription $record): string => $pricingService->formatRupiah((string) ($record->base_amount ?? $record->amount))),
                        TextEntry::make('bundle_promo_discount')
                            ->label('Diskon Promo Paket')
                            ->state(static fn (SaasSubscription $record): string => $pricingService->formatRupiah((string) ($record->bundle_promo_discount ?? '0.0000'))),
                        TextEntry::make('promo_code_snapshot')
                            ->label('Kode Promo')
                            ->badge()
                            ->color('success')
                            ->placeholder('-'),
                        TextEntry::make('promo_code_discount')
                            ->label('Diskon Kode Promo')
                            ->state(static fn (SaasSubscription $record): string => $pricingService->formatRupiah((string) ($record->promo_code_discount ?? '0.0000'))),
                        TextEntry::make('amount')
                            ->label('Total Dibayar')
                            ->weight('bold')
                            ->state(static fn (SaasSubscription $record): string => $pricingService->formatRupiah((string) $record->amount)),
                        TextEntry::make('created_at')
                            ->label('Tanggal Dibuat')
                            ->dateTime('d M Y H:i'),
                        TextEntry::make('paid_at')
                            ->label('Tanggal Lunas')
                            ->dateTime('d M Y H:i')
                            ->placeholder('-'),
                    ]),
            ]);
    }

    /**
     * Define the cross-tenant SUB-... subscription revenue table with bcmath total summarizer, filters, sync, and PDF actions.
     */
    public static function table(Table $table): Table
    {
        $moduleNamesById = SaasModule::query()->pluck('name', 'id');
        $exportService = app(SaasSubscriptionExportService::class);
        $pricingService = app(SaasCatalogPricingService::class);

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('order_number')
                    ->label('No. Tagihan')
                    ->fontFamily('mono')
                    ->weight('semibold')
                    ->copyable()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('company.name')
                    ->label('Perusahaan')
                    ->searchable()
                    ->sortable(),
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
                    ->formatStateUsing(static fn (mixed $state): string => $pricingService->formatRupiah((string) $state))
                    ->summarize(
                        Summarizer::make()
                            ->label('Total Sesuai Filter')
                            ->using(static function (QueryBuilder $query) use ($pricingService): string {
                                $amounts = $query->pluck('amount');
                                $total = '0.0000';

                                foreach ($amounts as $amt) {
                                    $total = bcadd($total, bcadd((string) $amt, '0', 4), 4);
                                }

                                return $pricingService->formatRupiah($total);
                            }),
                    )
                    ->sortable(),
                TextColumn::make('payment_channel')
                    ->label('Metode Bayar')
                    ->state(static fn (SaasSubscription $record): string => $exportService->resolvePaymentChannelLabel($record)),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (SubscriptionStatus $state): string => $exportService->resolveStatusLabel($state))
                    ->color(static fn (SubscriptionStatus $state): string => match ($state) {
                        SubscriptionStatus::Paid => 'success',
                        SubscriptionStatus::Pending => 'warning',
                        SubscriptionStatus::Cancelled => 'gray',
                        SubscriptionStatus::Expired, SubscriptionStatus::Failed => 'danger',
                    })
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Dibuat')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
                TextColumn::make('paid_at')
                    ->label('Lunas')
                    ->dateTime('d M Y H:i')
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        SubscriptionStatus::Paid->value => 'Lunas',
                        SubscriptionStatus::Pending->value => 'Menunggu Bayar',
                        SubscriptionStatus::Expired->value => 'Kedaluwarsa',
                        SubscriptionStatus::Cancelled->value => 'Dibatalkan',
                        SubscriptionStatus::Failed->value => 'Gagal',
                    ]),
                SelectFilter::make('bundle_id')
                    ->label('Paket Langganan')
                    ->options(static fn (): array => SaasBundle::query()->orderBy('sort_order')->pluck('name', 'id')->all()),
                TernaryFilter::make('uses_promo_code')
                    ->label('Pemakaian Kode Promo')
                    ->nullable()
                    ->queries(
                        true: static fn (Builder $query): Builder => $query->whereNotNull('promo_code_id'),
                        false: static fn (Builder $query): Builder => $query->whereNull('promo_code_id'),
                        blank: static fn (Builder $query): Builder => $query,
                    ),
                Filter::make('created_at')
                    ->label('Rentang Tanggal')
                    ->schema([
                        DatePicker::make('from')->label('Dari Tanggal'),
                        DatePicker::make('until')->label('Sampai Tanggal'),
                    ])
                    ->query(static function (Builder $query, array $data): Builder {
                        return $query
                            ->when(filled($data['from'] ?? null), static fn (Builder $q): Builder => $q->whereDate('created_at', '>=', (string) $data['from']))
                            ->when(filled($data['until'] ?? null), static fn (Builder $q): Builder => $q->whereDate('created_at', '<=', (string) $data['until']));
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make()->label('Detail'),
                    Action::make('downloadReceiptPdf')
                        ->label('Unduh Kwitansi PDF')
                        ->icon(Heroicon::OutlinedDocumentArrowDown)
                        ->color('gray')
                        ->url(static fn (SaasSubscription $record): string => route('platform.backoffice.subscriptions.receipt-pdf', [
                            'subscriptionId' => $record->getKey(),
                        ]))
                        ->openUrlInNewTab(),
                    Action::make('syncMidtrans')
                        ->label('Sync Status Midtrans')
                        ->icon(Heroicon::OutlinedArrowPath)
                        ->color('info')
                        ->visible(static fn (SaasSubscription $record): bool => $record->status === SubscriptionStatus::Pending)
                        ->action(static function (SaasSubscription $record): void {
                            try {
                                $synced = app(SaasMidtransWebhookService::class)->syncSubscriptionStatusFromMidtrans($record);

                                Notification::make()
                                    ->title("Status {$synced->order_number}: {$synced->status->value}")
                                    ->success()
                                    ->send();
                            } catch (DomainException $exception) {
                                Notification::make()
                                    ->title($exception->getMessage())
                                    ->danger()
                                    ->send();
                            }
                        }),
                ])
                    ->label('Aksi')
                    ->tooltip('Aksi')
                    ->icon(Heroicon::OutlinedEllipsisVertical)
                    ->color('gray')
                    ->dropdownPlacement('bottom-end'),
            ]);
    }

    /**
     * Register pages belonging to the SubscriptionInvoice resource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListSubscriptionInvoices::route('/'),
            'view' => ViewSubscriptionInvoice::route('/{record}'),
        ];
    }
}
