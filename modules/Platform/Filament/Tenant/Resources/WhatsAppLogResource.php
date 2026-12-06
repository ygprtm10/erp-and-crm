<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Tenant\Resources;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Enums\WhatsAppEventType;
use Modules\Platform\Enums\WhatsAppLogStatus;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use Modules\Platform\Filament\Tenant\Resources\WhatsAppLogResource\Pages\ListWhatsAppLogs;
use Modules\Platform\Models\WhatsAppNotificationLog;
use Modules\Platform\Services\FonnteWhatsAppService;
use UnitEnum;

/**
 * Read-only tenant-scoped audit resource for Fonnte WhatsApp notifications with retry support.
 */
class WhatsAppLogResource extends Resource
{
    use RequiresCompanyPermission;

    /**
     * Return the CompanyPermission required to audit WhatsApp notification logs.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManageCompanySettings;
    }
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = WhatsAppNotificationLog::class;

    /**
     * Explicit relationship name on App\Models\Company for Filament tenant scoping.
     */
    protected static ?string $tenantRelationshipName = 'whatsappNotificationLogs';

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Log Notifikasi WhatsApp';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Langganan & Pengaturan';

    /**
     * Sort order inside the Langganan & Pengaturan navigation group.
     */
    protected static ?int $navigationSort = 4;

    /**
     * Prevent creating log rows manually outside FonnteWhatsAppService.
     */
    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Prevent modifying historical WhatsApp notification logs.
     */
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /**
     * Prevent deleting audit notification logs.
     */
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * Define the listing table schema, filters, and resend action for failed deliveries.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Waktu')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('recipient_phone')
                    ->label('No. Tujuan')
                    ->searchable()
                    ->copyable(),
                TextColumn::make('event_type')
                    ->label('Pemicu')
                    ->badge()
                    ->formatStateUsing(static fn (WhatsAppEventType $state): string => $state->label()),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (WhatsAppLogStatus $state): string => $state->label())
                    ->color(static fn (WhatsAppLogStatus $state): string => $state->color()),
                TextColumn::make('message_body')
                    ->label('Isi Pesan')
                    ->limit(60)
                    ->wrap(),
                TextColumn::make('error_message')
                    ->label('Keterangan')
                    ->placeholder('-')
                    ->limit(50)
                    ->toggleable(),
                TextColumn::make('sent_at')
                    ->label('Terkirim')
                    ->dateTime()
                    ->placeholder('-')
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('event_type')
                    ->label('Pemicu')
                    ->options(collect(WhatsAppEventType::cases())->mapWithKeys(
                        static fn (WhatsAppEventType $type): array => [$type->value => $type->label()],
                    )->all()),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(collect(WhatsAppLogStatus::cases())->mapWithKeys(
                        static fn (WhatsAppLogStatus $status): array => [$status->value => $status->label()],
                    )->all()),
            ])
            ->recordActions([
                Action::make('resend')
                    ->label('Kirim Ulang')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->color('warning')
                    ->visible(static fn (WhatsAppNotificationLog $record): bool => $record->status === WhatsAppLogStatus::Failed)
                    ->action(function (WhatsAppNotificationLog $record): void {
                        $updated = app(FonnteWhatsAppService::class)->deliverExistingLog($record);

                        if ($updated->status === WhatsAppLogStatus::Sent) {
                            Notification::make()
                                ->title("Pesan ke {$updated->recipient_phone} berhasil dikirim ulang.")
                                ->success()
                                ->send();

                            return;
                        }

                        if ($updated->status === WhatsAppLogStatus::Skipped) {
                            Notification::make()
                                ->title($updated->error_message ?? 'Pengiriman dilewati.')
                                ->warning()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title($updated->error_message ?? 'Pengiriman ulang WhatsApp gagal.')
                            ->danger()
                            ->send();
                    }),
            ]);
    }

    /**
     * Register pages belonging to the WhatsAppLogResource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListWhatsAppLogs::route('/'),
        ];
    }
}

