<?php

declare(strict_types=1);

namespace Modules\Membership\Filament\Resources;

use App\Concerns\RequiresModule;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Modules\Membership\Enums\CheckInMethod;
use Modules\Membership\Filament\Resources\MemberCheckInResource\Pages\ListMemberCheckIns;
use Modules\Membership\Filament\Support\MembershipLabels;
use Modules\Membership\Models\MemberCheckIn;
use Modules\Membership\Services\MembershipCheckInService;
use UnitEnum;

/**
 * Tenant-scoped read-only Filament resource for auditing member check-ins and processing check-outs.
 */
class MemberCheckInResource extends Resource
{
    use RequiresModule;

    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = MemberCheckIn::class;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Riwayat Check-In';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Membership & Gym';

    /**
     * Sort order inside the Membership & Gym navigation group.
     */
    protected static ?int $navigationSort = 4;

    /**
     * Return the required module slug controlling access to this resource.
     */
    public static function requiredModuleSlug(): string
    {
        return 'membership';
    }

    /**
     * Enforce check-in creation strictly via MembershipCheckInPage or subscription actions.
     */
    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Prevent direct editing of historical attendance records.
     */
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /**
     * Prevent deleting check-in audit history.
     */
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * Define the member check-in history table columns, filters, and check-out action.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with([
                'subscription.plan',
                'contact',
                'branch',
                'checkedInBy',
            ]))
            ->defaultSort('checked_in_at', 'desc')
            ->columns([
                TextColumn::make('subscription.member_code')
                    ->label('Kode Member')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('contact.name')
                    ->label('Nama Member')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('subscription.plan.name')
                    ->label('Paket')
                    ->toggleable(),
                TextColumn::make('branch.name')
                    ->label('Cabang')
                    ->placeholder('-'),
                TextColumn::make('method')
                    ->label('Metode')
                    ->badge()
                    ->formatStateUsing(static fn (CheckInMethod $state): string => MembershipLabels::checkInMethodLabel($state))
                    ->color(static fn (CheckInMethod $state): string => MembershipLabels::checkInMethodColor($state)),
                TextColumn::make('visits_deducted')
                    ->label('Kuota Dipotong')
                    ->numeric()
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('checked_in_at')
                    ->label('Waktu Check-In')
                    ->dateTime('d M Y H:i:s')
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('checked_out_at')
                    ->label('Waktu Check-Out')
                    ->dateTime('d M Y H:i:s')
                    ->placeholder('Masih di Lokasi')
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('checkedInBy.name')
                    ->label('Petugas')
                    ->placeholder('Mandiri / Sistem')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('branch_id')
                    ->label('Cabang')
                    ->relationship('branch', 'name'),
                SelectFilter::make('method')
                    ->label('Metode')
                    ->options(MembershipLabels::checkInMethodOptions()),
                Filter::make('checked_in_date')
                    ->label('Rentang Tanggal Kunjungan')
                    ->schema([
                        DatePicker::make('checked_in_from')
                            ->label('Dari Tanggal'),
                        DatePicker::make('checked_in_until')
                            ->label('Sampai Tanggal'),
                    ])
                    ->query(static function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                ! empty($data['checked_in_from']),
                                static fn (Builder $q): Builder => $q->whereDate('checked_in_at', '>=', $data['checked_in_from']),
                            )
                            ->when(
                                ! empty($data['checked_in_until']),
                                static fn (Builder $q): Builder => $q->whereDate('checked_in_at', '<=', $data['checked_in_until']),
                            );
                    }),
            ])
            ->recordActions([
                Action::make('checkOut')
                    ->label('Check-Out')
                    ->icon(Heroicon::OutlinedArrowLeftOnRectangle)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(static fn (MemberCheckIn $record): bool => $record->checked_out_at === null)
                    ->action(static function (MemberCheckIn $record): void {
                        try {
                            app(MembershipCheckInService::class)->checkOut($record);

                            Notification::make()
                                ->title('Check-out member berhasil dicatat.')
                                ->success()
                                ->send();
                        } catch (DomainException|InvalidArgumentException $exception) {
                            Notification::make()
                                ->title('Gagal check-out member')
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
            ]);
    }

    /**
     * Register the pages belonging to this resource.
     *
     * @return array<string, \Filament\Resources\Pages\PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListMemberCheckIns::route('/'),
        ];
    }
}

