<?php

declare(strict_types=1);

namespace Modules\Membership\Filament\Resources;

use App\Concerns\RequiresModule;
use App\Models\Company;
use BackedEnum;
use Carbon\CarbonInterface;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Membership\Enums\CheckInMethod;
use Modules\Membership\Enums\MembershipStatus;
use Modules\Membership\Filament\Resources\MemberSubscriptionResource\Pages\ListMemberSubscriptions;
use Modules\Membership\Filament\Resources\MemberSubscriptionResource\Pages\ViewMemberSubscription;
use Modules\Membership\Filament\Resources\MemberSubscriptionResource\RelationManagers\CheckInsRelationManager;
use Modules\Membership\Filament\Resources\MemberSubscriptionResource\RelationManagers\FreezeLogsRelationManager;
use Modules\Membership\Filament\Support\MembershipLabels;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Models\MemberSubscription;
use Modules\Membership\Services\MembershipCheckInService;
use Modules\Membership\Services\MembershipFreezeService;
use Modules\Membership\Services\MembershipSubscriptionService;
use UnitEnum;

/**
 * Tenant-scoped Filament resource for managing member subscriptions, freeze cycles, and QR cards.
 */
class MemberSubscriptionResource extends Resource
{
    use RequiresModule;

    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = MemberSubscription::class;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Langganan Member';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Membership & Gym';

    /**
     * Sort order inside the Membership & Gym navigation group.
     */
    protected static ?int $navigationSort = 3;

    /**
     * Return the required module slug controlling access to this resource.
     */
    public static function requiredModuleSlug(): string
    {
        return 'membership';
    }

    /**
     * Enforce subscription enrollment through the service-backed registration action.
     */
    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Prevent direct form editing so lifecycle transitions occur only via domain services.
     */
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /**
     * Prevent deleting subscription records to preserve financial and attendance audit history.
     */
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * Define the read-only detail infolist schema for viewing a member subscription.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Keanggotaan Member')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('member_code')
                            ->label('Kode Member')
                            ->badge()
                            ->copyable(),
                        TextEntry::make('contact.name')
                            ->label('Nama Member'),
                        TextEntry::make('contact.phone')
                            ->label('No. Telepon')
                            ->placeholder('-'),
                        TextEntry::make('plan.name')
                            ->label('Paket Membership'),
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->formatStateUsing(static fn (MembershipStatus $state): string => MembershipLabels::statusLabel($state))
                            ->color(static fn (MembershipStatus $state): string => MembershipLabels::statusColor($state)),
                        TextEntry::make('branch.name')
                            ->label('Cabang Asal')
                            ->placeholder('-'),
                        TextEntry::make('starts_at')
                            ->label('Mulai Aktif')
                            ->dateTime('d M Y H:i'),
                        TextEntry::make('expires_at')
                            ->label('Berakhir Pada')
                            ->dateTime('d M Y H:i')
                            ->placeholder('Tanpa Batas Waktu'),
                        TextEntry::make('qr_token')
                            ->label('Token QR Check-In')
                            ->fontFamily('mono')
                            ->copyable(),
                    ]),
                Section::make('Saldo Kuota & Riwayat Freeze')
                    ->columns(4)
                    ->schema([
                        TextEntry::make('remaining_visits')
                            ->label('Sisa Kunjungan')
                            ->placeholder('Unlimited')
                            ->extraAttributes(['class' => 'tabular-nums']),
                        TextEntry::make('total_visits_used')
                            ->label('Total Kunjungan')
                            ->extraAttributes(['class' => 'tabular-nums']),
                        TextEntry::make('total_frozen_days')
                            ->label('Total Hari Freeze')
                            ->suffix(' hari')
                            ->extraAttributes(['class' => 'tabular-nums']),
                        TextEntry::make('freeze_ends_at')
                            ->label('Rencana Selesai Freeze')
                            ->dateTime('d M Y H:i')
                            ->placeholder('-'),
                        TextEntry::make('notes')
                            ->label('Catatan')
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Define the member subscriptions listing table schema, filters, and workflow actions.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with(['contact', 'plan', 'branch']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('member_code')
                    ->label('Kode Member')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('contact.name')
                    ->label('Nama Member')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('plan.name')
                    ->label('Paket')
                    ->sortable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (MembershipStatus $state): string => MembershipLabels::statusLabel($state))
                    ->color(static fn (MembershipStatus $state): string => MembershipLabels::statusColor($state)),
                TextColumn::make('expires_at')
                    ->label('Masa Berlaku')
                    ->dateTime('d M Y H:i')
                    ->placeholder('Tanpa Batas')
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('remaining_visits')
                    ->label('Sisa Kunjungan')
                    ->numeric()
                    ->placeholder('Unlimited')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('total_visits_used')
                    ->label('Total Kunjungan')
                    ->numeric()
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('branch.name')
                    ->label('Cabang')
                    ->placeholder('-')
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(MembershipLabels::statusOptions()),
                SelectFilter::make('membership_plan_id')
                    ->label('Paket Membership')
                    ->relationship('plan', 'name'),
                Filter::make('expiring_soon')
                    ->label('Akan Habis <= 7 Hari')
                    ->query(static function (Builder $query): Builder {
                        return $query
                            ->where('status', MembershipStatus::Active->value)
                            ->whereNotNull('expires_at')
                            ->whereBetween('expires_at', [now(), now()->addDays(7)]);
                    }),
            ])
            ->recordActions([
                ViewAction::make(),
                ...static::getSubscriptionActions(),
            ]);
    }

    /**
     * Build the header action to enroll a new member or renew an existing subscription via service.
     */
    public static function getRegisterOrRenewAction(): Action
    {
        return Action::make('registerOrRenewMember')
            ->label('Daftarkan / Perpanjang Member')
            ->icon(Heroicon::OutlinedUserPlus)
            ->color('primary')
            ->schema([
                Select::make('contact_id')
                    ->label('Kontak Member')
                    ->searchable()
                    ->required()
                    ->options(static function (): array {
                        $tenant = Filament::getTenant();

                        if (! $tenant instanceof Company) {
                            return [];
                        }

                        return Contact::query()
                            ->where('company_id', $tenant->getKey())
                            ->orderBy('name')
                            ->get()
                            ->mapWithKeys(static fn (Contact $contact): array => [
                                $contact->getKey() => sprintf('%s (%s)', $contact->name, $contact->code),
                            ])
                            ->all();
                    }),
                Select::make('membership_plan_id')
                    ->label('Paket Membership')
                    ->searchable()
                    ->required()
                    ->options(static function (): array {
                        $tenant = Filament::getTenant();

                        if (! $tenant instanceof Company) {
                            return [];
                        }

                        return MembershipPlan::query()
                            ->where('company_id', $tenant->getKey())
                            ->where('is_active', true)
                            ->orderBy('name')
                            ->get()
                            ->mapWithKeys(static fn (MembershipPlan $plan): array => [
                                $plan->getKey() => sprintf(
                                    '%s — %s',
                                    $plan->name,
                                    MembershipLabels::formatRupiah((string) $plan->price),
                                ),
                            ])
                            ->all();
                    }),
                Select::make('branch_id')
                    ->label('Cabang (Opsional)')
                    ->searchable()
                    ->nullable()
                    ->options(static function (): array {
                        $tenant = Filament::getTenant();

                        if (! $tenant instanceof Company) {
                            return [];
                        }

                        return Branch::query()
                            ->where('company_id', $tenant->getKey())
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all();
                    }),
                TextInput::make('quantity')
                    ->label('Jumlah Paket / Periode')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->default(1)
                    ->required(),
            ])
            ->action(static function (array $data): void {
                $tenant = Filament::getTenant();

                if (! $tenant instanceof Company) {
                    return;
                }

                $contact = Contact::query()
                    ->where('company_id', $tenant->getKey())
                    ->find($data['contact_id'] ?? null);

                $plan = MembershipPlan::query()
                    ->where('company_id', $tenant->getKey())
                    ->find($data['membership_plan_id'] ?? null);

                if (! $contact instanceof Contact || ! $plan instanceof MembershipPlan) {
                    Notification::make()
                        ->title('Kontak atau paket membership tidak valid untuk tenant ini.')
                        ->danger()
                        ->send();

                    return;
                }

                $branchId = ! empty($data['branch_id']) ? (int) $data['branch_id'] : null;
                $quantity = max(1, (int) ($data['quantity'] ?? 1));

                try {
                    $subscription = app(MembershipSubscriptionService::class)->subscribeOrRenew(
                        contact: $contact,
                        plan: $plan,
                        branchId: $branchId,
                        orderId: null,
                        quantity: $quantity,
                    );

                    Notification::make()
                        ->title('Keanggotaan berhasil didaftarkan / diperpanjang.')
                        ->body("Kode Member: {$subscription->member_code}")
                        ->success()
                        ->send();
                } catch (DomainException|InvalidArgumentException $exception) {
                    Notification::make()
                        ->title('Gagal memproses pendaftaran member')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * Build shared row and detail-page workflow actions backed strictly by Membership domain services.
     *
     * @return array<int, Action>
     */
    public static function getSubscriptionActions(): array
    {
        return [
            Action::make('manualCheckIn')
                ->label('Check-In Manual')
                ->icon(Heroicon::OutlinedArrowRightOnRectangle)
                ->color('success')
                ->visible(static fn (MemberSubscription $record): bool => $record->status === MembershipStatus::Active)
                ->schema([
                    Select::make('branch_id')
                        ->label('Cabang Check-In')
                        ->nullable()
                        ->default(static fn (MemberSubscription $record): ?int => $record->branch_id)
                        ->options(static function (): array {
                            $tenant = Filament::getTenant();

                            if (! $tenant instanceof Company) {
                                return [];
                            }

                            return Branch::query()
                                ->where('company_id', $tenant->getKey())
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all();
                        }),
                    Textarea::make('notes')
                        ->label('Catatan (Opsional)')
                        ->rows(2),
                ])
                ->action(static function (MemberSubscription $record, array $data): void {
                    $branchId = ! empty($data['branch_id']) ? (int) $data['branch_id'] : null;
                    $notes = isset($data['notes']) && trim((string) $data['notes']) !== ''
                        ? trim((string) $data['notes'])
                        : null;

                    try {
                        app(MembershipCheckInService::class)->checkInBySubscription(
                            subscription: $record,
                            method: CheckInMethod::Manual,
                            branchId: $branchId,
                            checkedInBy: Auth::id(),
                            notes: $notes,
                        );

                        Notification::make()
                            ->title('Check-in manual member berhasil dicatat.')
                            ->success()
                            ->send();
                    } catch (DomainException|InvalidArgumentException $exception) {
                        Notification::make()
                            ->title('Check-in manual ditolak')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('freezeSubscription')
                ->label('Freeze Keanggotaan')
                ->icon(Heroicon::OutlinedPauseCircle)
                ->color('info')
                ->visible(static fn (MemberSubscription $record): bool => $record->status === MembershipStatus::Active && (bool) $record->plan?->allow_freeze)
                ->schema([
                    DateTimePicker::make('planned_unfreeze_at')
                        ->label('Rencana Tanggal Aktif Kembali (Opsional)')
                        ->native(false)
                        ->nullable(),
                    Textarea::make('reason')
                        ->label('Alasan Freeze / Cuti')
                        ->required()
                        ->rows(2),
                ])
                ->action(static function (MemberSubscription $record, array $data): void {
                    $plannedAt = ! empty($data['planned_unfreeze_at'])
                        ? Date::parse((string) $data['planned_unfreeze_at'])
                        : null;
                    $reason = (string) ($data['reason'] ?? '');

                    try {
                        app(MembershipFreezeService::class)->freezeSubscription(
                            subscription: $record,
                            plannedUnfreezeAt: $plannedAt instanceof CarbonInterface ? $plannedAt : null,
                            reason: $reason,
                            userId: Auth::id(),
                        );

                        Notification::make()
                            ->title('Keanggotaan member berhasil di-freeze.')
                            ->success()
                            ->send();
                    } catch (DomainException|InvalidArgumentException $exception) {
                        Notification::make()
                            ->title('Gagal freeze keanggotaan')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('unfreezeSubscription')
                ->label('Aktifkan Kembali (Unfreeze)')
                ->icon(Heroicon::OutlinedPlayCircle)
                ->color('success')
                ->requiresConfirmation()
                ->visible(static fn (MemberSubscription $record): bool => $record->status === MembershipStatus::Frozen)
                ->action(static function (MemberSubscription $record): void {
                    try {
                        $unfrozen = app(MembershipFreezeService::class)->unfreezeSubscription($record);

                        Notification::make()
                            ->title('Keanggotaan berhasil diaktifkan kembali.')
                            ->body($unfrozen->expires_at !== null
                                ? 'Masa berlaku diperpanjang hingga '.$unfrozen->expires_at->format('d M Y H:i')
                                : 'Status keanggotaan kembali aktif.')
                            ->success()
                            ->send();
                    } catch (DomainException|InvalidArgumentException $exception) {
                        Notification::make()
                            ->title('Gagal mengaktifkan kembali keanggotaan')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('cancelSubscription')
                ->label('Batalkan Keanggotaan')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->requiresConfirmation()
                ->visible(static fn (MemberSubscription $record): bool => in_array($record->status, [
                    MembershipStatus::Pending,
                    MembershipStatus::Active,
                    MembershipStatus::Frozen,
                ], true))
                ->schema([
                    Textarea::make('reason')
                        ->label('Alasan Pembatalan (Opsional)')
                        ->rows(2),
                ])
                ->action(static function (MemberSubscription $record, array $data): void {
                    try {
                        app(MembershipSubscriptionService::class)->cancelSubscription(
                            subscription: $record,
                            reason: isset($data['reason']) ? (string) $data['reason'] : null,
                        );

                        Notification::make()
                            ->title('Keanggotaan member berhasil dibatalkan.')
                            ->warning()
                            ->send();
                    } catch (DomainException|InvalidArgumentException $exception) {
                        Notification::make()
                            ->title('Gagal membatalkan keanggotaan')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('viewQrCard')
                ->label('Lihat Kartu & Token QR')
                ->icon(Heroicon::OutlinedQrCode)
                ->color('gray')
                ->modalHeading(static fn (MemberSubscription $record): string => 'Kartu Member — '.$record->member_code)
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Tutup')
                ->schema([
                    Section::make('Identitas Kartu & Akses QR')
                        ->columns(2)
                        ->schema([
                            TextEntry::make('member_code')
                                ->label('Kode Member')
                                ->state(static fn (MemberSubscription $record): string => $record->member_code)
                                ->badge()
                                ->copyable(),
                            TextEntry::make('status_display')
                                ->label('Status')
                                ->state(static fn (MemberSubscription $record): string => MembershipLabels::statusLabel($record->status))
                                ->badge()
                                ->color(static fn (MemberSubscription $record): string => MembershipLabels::statusColor($record->status)),
                            TextEntry::make('contact_name')
                                ->label('Nama Member')
                                ->state(static fn (MemberSubscription $record): string => $record->contact?->name ?? '-'),
                            TextEntry::make('plan_name')
                                ->label('Paket Membership')
                                ->state(static fn (MemberSubscription $record): string => $record->plan?->name ?? '-'),
                            TextEntry::make('expires_display')
                                ->label('Berlaku Hingga')
                                ->state(static fn (MemberSubscription $record): string => $record->expires_at?->format('d M Y H:i') ?? 'Tanpa Batas Waktu'),
                            TextEntry::make('quota_display')
                                ->label('Sisa Kuota Kunjungan')
                                ->state(static fn (MemberSubscription $record): string => $record->remaining_visits !== null ? $record->remaining_visits.' kunjungan' : 'Unlimited'),
                            TextEntry::make('qr_token')
                                ->label('Token QR Check-In')
                                ->state(static fn (MemberSubscription $record): string => $record->qr_token)
                                ->fontFamily('mono')
                                ->copyable()
                                ->columnSpanFull(),
                        ]),
                ]),
        ];
    }

    /**
     * Register read-only audit trail relation managers for check-ins and freeze logs.
     *
     * @return array<int, class-string>
     */
    public static function getRelations(): array
    {
        return [
            CheckInsRelationManager::class,
            FreezeLogsRelationManager::class,
        ];
    }

    /**
     * Register the pages belonging to this resource.
     *
     * @return array<string, \Filament\Resources\Pages\PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListMemberSubscriptions::route('/'),
            'view' => ViewMemberSubscription::route('/{record}'),
        ];
    }
}

