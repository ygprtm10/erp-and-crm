<?php

declare(strict_types=1);

namespace Modules\Membership\Filament\Resources;

use App\Concerns\RequiresModule;
use App\Models\Company;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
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
use Modules\Membership\Support\MembershipUiContext;
use UnitEnum;

/**
 * Tenant-scoped read-only Filament resource for auditing member check-ins and processing check-outs.
 */
class MemberCheckInResource extends Resource
{
    use RequiresModule {
        canAccess as protected hasRequiredModuleAccess;
    }

    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = MemberCheckIn::class;

    /**
     * Preserve the stable /member-check-ins route slug across dynamic industry labels.
     */
    protected static ?string $slug = 'member-check-ins';

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    /**
     * The fallback navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Riwayat Check-In';

    /**
     * The fallback navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Membership';

    /**
     * Sort order inside the Membership navigation group.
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
     * Allow access only when the membership module is active and the tenant profile supports check-in features.
     */
    public static function canAccess(): bool
    {
        if (! static::hasRequiredModuleAccess()) {
            return false;
        }

        return MembershipUiContext::showCheckInFeatures(self::resolveTenant());
    }

    /**
     * Register sidebar navigation only when the tenant has both membership access and check-in features enabled.
     */
    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess() && parent::shouldRegisterNavigation();
    }

    /**
     * Resolve the context-aware sidebar navigation group for the active tenant.
     */
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return MembershipUiContext::navigationGroup(self::resolveTenant());
    }

    /**
     * Resolve the context-aware sidebar navigation label for the active tenant.
     */
    public static function getNavigationLabel(): string
    {
        return MembershipUiContext::checkInLogNavigationLabel(self::resolveTenant());
    }

    /**
     * Resolve the context-aware singular model label for the active tenant.
     */
    public static function getModelLabel(): string
    {
        return MembershipUiContext::checkInLogNavigationLabel(self::resolveTenant());
    }

    /**
     * Resolve the context-aware plural model label for the active tenant.
     */
    public static function getPluralModelLabel(): string
    {
        return MembershipUiContext::checkInLogNavigationLabel(self::resolveTenant());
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
                    ->label(static fn (): string => MembershipUiContext::memberContactLabel(self::resolveTenant()))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('subscription.plan.name')
                    ->label(static fn (): string => MembershipUiContext::packageModelLabel(self::resolveTenant()))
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

    /**
     * Resolve the active Filament tenant company safely when evaluating navigation and access rules.
     */
    private static function resolveTenant(): ?Company
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company ? $tenant : null;
    }
}

