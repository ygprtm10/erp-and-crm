<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources;

use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Modules\Platform\Filament\Admin\Resources\PlatformWebhookLogResource\Pages\ListPlatformWebhookLogs;
use Modules\Platform\Filament\Admin\Resources\PlatformWebhookLogResource\Pages\ViewPlatformWebhookLog;
use Modules\Platform\Models\PlatformWebhookLog;
use UnitEnum;

/**
 * Read-only Super Admin resource displaying sanitized incoming Platform Midtrans webhook logs.
 */
class PlatformWebhookLogResource extends Resource
{
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = PlatformWebhookLog::class;

    /**
     * Explicit URL slug for /backoffice/platform-webhook-logs.
     */
    protected static ?string $slug = 'platform-webhook-logs';

    /**
     * Disable tenant scoping on the non-tenant Super Admin panel.
     */
    protected static bool $isScopedToTenant = false;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSignal;

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Sistem & Monitoring';

    /**
     * The Indonesian navigation label shown in /backoffice.
     */
    protected static ?string $navigationLabel = 'Log Webhook Midtrans';

    /**
     * The singular model label.
     */
    protected static ?string $modelLabel = 'Log Webhook';

    /**
     * The plural model label.
     */
    protected static ?string $pluralModelLabel = 'Log Webhook Midtrans';

    /**
     * Sort order inside Sistem & Monitoring.
     */
    protected static ?int $navigationSort = 2;

    /**
     * Enforce strict read-only audit log immutability.
     */
    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Define the read-only detail infolist including formatted JSON payload.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Ringkasan Webhook Midtrans Platform')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('received_at')
                            ->label('Waktu Diterima')
                            ->dateTime('d M Y H:i:s'),
                        TextEntry::make('order_id')
                            ->label('Order ID')
                            ->fontFamily('mono')
                            ->placeholder('-'),
                        TextEntry::make('transaction_status')
                            ->label('Status Transaksi Midtrans')
                            ->badge()
                            ->placeholder('-'),
                        TextEntry::make('http_status')
                            ->label('HTTP Status')
                            ->badge(),
                        IconEntry::make('signature_valid')
                            ->label('Signature Valid')
                            ->boolean(),
                        TextEntry::make('processed_status')
                            ->label('Status Pemrosesan')
                            ->badge()
                            ->color(static fn (string $state): string => match ($state) {
                                'processed' => 'success',
                                'ignored' => 'warning',
                                'failed' => 'danger',
                                default => 'gray',
                            }),
                        TextEntry::make('error_message')
                            ->label('Pesan Error')
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ]),

                Section::make('Payload JSON Tersanitasi')
                    ->description('Server Key dan header autentikasi selalu disaring sebelum disimpan.')
                    ->schema([
                        TextEntry::make('formatted_payload')
                            ->label('Payload')
                            ->fontFamily('mono')
                            ->state(static fn (PlatformWebhookLog $record): string => json_encode($record->payload ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}'),
                    ]),
            ]);
    }

    /**
     * Define the read-only webhook log table with status and signature filters.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('received_at', 'desc')
            ->columns([
                TextColumn::make('received_at')
                    ->label('Waktu Diterima')
                    ->dateTime('d M Y H:i:s')
                    ->sortable(),
                TextColumn::make('order_id')
                    ->label('Order ID')
                    ->fontFamily('mono')
                    ->searchable()
                    ->placeholder('-'),
                TextColumn::make('transaction_status')
                    ->label('Status Transaksi')
                    ->badge()
                    ->color('info')
                    ->placeholder('-'),
                TextColumn::make('http_status')
                    ->label('HTTP')
                    ->badge()
                    ->color(static fn (?int $state): string => $state !== null && $state < 300 ? 'success' : 'danger'),
                IconColumn::make('signature_valid')
                    ->label('Signature')
                    ->boolean(),
                TextColumn::make('processed_status')
                    ->label('Pemrosesan')
                    ->badge()
                    ->formatStateUsing(static fn (string $state): string => match ($state) {
                        'processed' => 'Diproses',
                        'ignored' => 'Diabaikan',
                        'failed' => 'Gagal',
                        default => ucfirst($state),
                    })
                    ->color(static fn (string $state): string => match ($state) {
                        'processed' => 'success',
                        'ignored' => 'warning',
                        'failed' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('error_message')
                    ->label('Catatan / Error')
                    ->limit(45)
                    ->placeholder('-'),
            ])
            ->filters([
                SelectFilter::make('processed_status')
                    ->label('Status Pemrosesan')
                    ->options([
                        'processed' => 'Diproses',
                        'ignored' => 'Diabaikan',
                        'failed' => 'Gagal',
                    ]),
                TernaryFilter::make('signature_valid')
                    ->label('Validitas Signature'),
            ])
            ->recordActions([
                ViewAction::make()->label('Detail'),
            ]);
    }

    /**
     * Register pages belonging to the PlatformWebhookLog resource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListPlatformWebhookLogs::route('/'),
            'view' => ViewPlatformWebhookLog::route('/{record}'),
        ];
    }
}
