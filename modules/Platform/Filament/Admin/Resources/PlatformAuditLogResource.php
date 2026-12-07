<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources;

use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Modules\Platform\Filament\Admin\Resources\PlatformAuditLogResource\Pages\ListPlatformAuditLogs;
use Modules\Platform\Filament\Admin\Resources\PlatformAuditLogResource\Pages\ViewPlatformAuditLog;
use Modules\Platform\Models\PlatformAuditLog;
use UnitEnum;

/**
 * Read-only Super Admin resource displaying immutable audit logs of sensitive Backoffice actions.
 */
class PlatformAuditLogResource extends Resource
{
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = PlatformAuditLog::class;

    /**
     * Explicit URL slug for /backoffice/platform-audit-logs.
     */
    protected static ?string $slug = 'platform-audit-logs';

    /**
     * Disable tenant scoping on the non-tenant Super Admin panel.
     */
    protected static bool $isScopedToTenant = false;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Sistem & Monitoring';

    /**
     * The Indonesian navigation label shown in /backoffice.
     */
    protected static ?string $navigationLabel = 'Audit Log Admin';

    /**
     * The singular model label.
     */
    protected static ?string $modelLabel = 'Audit Log';

    /**
     * The plural model label.
     */
    protected static ?string $pluralModelLabel = 'Audit Log Admin';

    /**
     * Sort order inside Sistem & Monitoring.
     */
    protected static ?int $navigationSort = 3;

    /**
     * Enforce strict read-only audit log immutability.
     */
    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Eager-load the acting Super Admin user to prevent N+1 queries.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('adminUser');
    }

    /**
     * Define the read-only detail infolist for an audit log record.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Detail Aktivitas Super Admin')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('created_at')
                            ->label('Waktu')
                            ->dateTime('d M Y H:i:s'),
                        TextEntry::make('adminUser.name')
                            ->label('Admin')
                            ->placeholder('Sistem'),
                        TextEntry::make('action')
                            ->label('Aksi')
                            ->badge()
                            ->color('primary'),
                        TextEntry::make('subject_type')
                            ->label('Objek')
                            ->placeholder('-'),
                        TextEntry::make('subject_id')
                            ->label('ID Objek')
                            ->placeholder('-'),
                        TextEntry::make('ip_address')
                            ->label('Alamat IP')
                            ->placeholder('-'),
                        TextEntry::make('summary')
                            ->label('Ringkasan')
                            ->columnSpanFull(),
                    ]),

                Section::make('Metadata Tersanitasi')
                    ->schema([
                        TextEntry::make('formatted_metadata')
                            ->label('JSON Metadata')
                            ->fontFamily('mono')
                            ->state(static fn (PlatformAuditLog $record): string => json_encode($record->metadata ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}'),
                    ]),
            ]);
    }

    /**
     * Define the read-only audit log table with action filtering.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Waktu')
                    ->dateTime('d M Y H:i:s')
                    ->sortable(),
                TextColumn::make('adminUser.name')
                    ->label('Admin')
                    ->placeholder('Sistem')
                    ->searchable(),
                TextColumn::make('action')
                    ->label('Aksi')
                    ->badge()
                    ->color('primary')
                    ->searchable(),
                TextColumn::make('summary')
                    ->label('Ringkasan Aktivitas')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('ip_address')
                    ->label('IP')
                    ->fontFamily('mono')
                    ->placeholder('-'),
            ])
            ->filters([
                SelectFilter::make('action')
                    ->label('Jenis Aksi')
                    ->options([
                        'bundle.created' => 'Buat Paket',
                        'bundle.updated' => 'Ubah Paket',
                        'module.created' => 'Buat Modul',
                        'module.updated' => 'Ubah Modul',
                        'promo_code.created' => 'Buat Kode Promo',
                        'promo_code.updated' => 'Ubah Kode Promo',
                        'company.trial_extended' => 'Perpanjang Trial',
                        'company.modules_updated' => 'Ubah Modul Perusahaan',
                        'company.bundle_applied' => 'Terapkan Paket Perusahaan',
                        'user.email_verified_manually' => 'Verifikasi Email Manual',
                        'payment_settings.updated' => 'Ubah Pengaturan Midtrans',
                    ]),
            ])
            ->recordActions([
                ViewAction::make()->label('Detail'),
            ]);
    }

    /**
     * Register pages belonging to the PlatformAuditLog resource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListPlatformAuditLogs::route('/'),
            'view' => ViewPlatformAuditLog::route('/{record}'),
        ];
    }
}
