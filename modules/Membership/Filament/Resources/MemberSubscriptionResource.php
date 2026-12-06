<?php

declare(strict_types=1);

namespace Modules\Membership\Filament\Resources;

use App\Concerns\RequiresModule;
use App\Models\Company;
use App\Models\User;
use BackedEnum;
use Carbon\CarbonInterface;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Models\Account;
use Modules\Core\Actions\CreateQuickContactAction;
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
use Modules\Membership\Services\MembershipBillingService;
use Modules\Membership\Services\MembershipCheckInService;
use Modules\Membership\Services\MembershipFreezeService;
use Modules\Membership\Services\MembershipSubscriptionService;
use Modules\Membership\Support\MembershipUiContext;
use Modules\Platform\Enums\WhatsAppLogStatus;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Models\Order;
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
     * Preserve the stable /member-subscriptions route slug across dynamic industry labels.
     */
    protected static ?string $slug = 'member-subscriptions';

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    /**
     * The fallback navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Langganan Member';

    /**
     * The fallback navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Membership';

    /**
     * Sort order inside the Membership navigation group.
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
        return MembershipUiContext::subscriptionNavigationLabel(self::resolveTenant());
    }

    /**
     * Resolve the context-aware singular model label for the active tenant.
     */
    public static function getModelLabel(): string
    {
        return MembershipUiContext::subscriptionModelLabel(self::resolveTenant());
    }

    /**
     * Resolve the context-aware plural model label for the active tenant.
     */
    public static function getPluralModelLabel(): string
    {
        return MembershipUiContext::subscriptionNavigationLabel(self::resolveTenant());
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
                Section::make(static fn (): string => 'Informasi '.MembershipUiContext::subscriptionModelLabel(self::resolveTenant()))
                    ->columns(3)
                    ->schema([
                        TextEntry::make('member_code')
                            ->label('Kode')
                            ->badge()
                            ->copyable(),
                        TextEntry::make('contact.name')
                            ->label(static fn (): string => MembershipUiContext::memberContactLabel(self::resolveTenant())),
                        TextEntry::make('contact.phone')
                            ->label('No. Telepon')
                            ->placeholder('-'),
                        TextEntry::make('plan.name')
                            ->label(static fn (): string => MembershipUiContext::packageModelLabel(self::resolveTenant())),
                        TextEntry::make('unit_label')
                            ->label(static fn (): string => MembershipUiContext::unitFieldLabel(self::resolveTenant()))
                            ->state(static fn (MemberSubscription $record): ?string => $record->unit_label ?? $record->notes)
                            ->placeholder('-')
                            ->visible(static fn (): bool => MembershipUiContext::showUnitField(self::resolveTenant())),
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->formatStateUsing(static fn (MembershipStatus $state): string => MembershipLabels::statusLabel($state))
                            ->color(static fn (MembershipStatus $state): string => MembershipLabels::statusColor($state)),
                        TextEntry::make('branch.name')
                            ->label('Cabang Asal')
                            ->placeholder('-'),
                        TextEntry::make('pendingRenewalOrder.order_number')
                            ->label('Tagihan Aktif')
                            ->badge()
                            ->color('warning')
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
                            ->copyable()
                            ->visible(static fn (): bool => MembershipUiContext::showCheckInFeatures(self::resolveTenant())),
                    ]),
                Section::make(static fn (): string => MembershipUiContext::showQuotaColumn(self::resolveTenant()) ? 'Saldo Kuota & Riwayat Freeze' : 'Catatan & Riwayat')
                    ->columns(4)
                    ->schema([
                        TextEntry::make('remaining_visits')
                            ->label(static fn (): string => MembershipUiContext::quotaLabel(self::resolveTenant()))
                            ->placeholder('Unlimited')
                            ->extraAttributes(['class' => 'tabular-nums'])
                            ->visible(static fn (): bool => MembershipUiContext::showQuotaColumn(self::resolveTenant())),
                        TextEntry::make('total_visits_used')
                            ->label('Total Kunjungan')
                            ->extraAttributes(['class' => 'tabular-nums'])
                            ->visible(static fn (): bool => MembershipUiContext::showCheckInFeatures(self::resolveTenant())),
                        TextEntry::make('total_frozen_days')
                            ->label('Total Hari Freeze')
                            ->suffix(' hari')
                            ->extraAttributes(['class' => 'tabular-nums'])
                            ->visible(static fn (): bool => ! MembershipUiContext::isKost(self::resolveTenant())),
                        TextEntry::make('freeze_ends_at')
                            ->label('Rencana Selesai Freeze')
                            ->dateTime('d M Y H:i')
                            ->placeholder('-')
                            ->visible(static fn (): bool => ! MembershipUiContext::isKost(self::resolveTenant())),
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
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with(['contact', 'plan', 'branch', 'pendingRenewalOrder']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('member_code')
                    ->label('Kode')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('contact.name')
                    ->label(static fn (): string => MembershipUiContext::memberContactLabel(self::resolveTenant()))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('plan.name')
                    ->label(static fn (): string => MembershipUiContext::packageModelLabel(self::resolveTenant()))
                    ->sortable(),
                TextColumn::make('unit_label')
                    ->label(static fn (): string => MembershipUiContext::unitFieldLabel(self::resolveTenant()))
                    ->state(static fn (MemberSubscription $record): ?string => $record->unit_label ?? $record->notes)
                    ->placeholder('-')
                    ->searchable(query: static fn (Builder $query, string $search): Builder => $query->where(static function (Builder $subQuery) use ($search): void {
                        $subQuery->where('unit_label', 'like', "%{$search}%")
                            ->orWhere('notes', 'like', "%{$search}%");
                    }))
                    ->visible(static fn (): bool => MembershipUiContext::showUnitField(self::resolveTenant())),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (MembershipStatus $state): string => MembershipLabels::statusLabel($state))
                    ->color(static fn (MembershipStatus $state): string => MembershipLabels::statusColor($state)),
                TextColumn::make('billing_status')
                    ->label('Status Tagihan')
                    ->badge()
                    ->state(static fn (MemberSubscription $record): string => $record->hasActivePendingOrder() && $record->pendingRenewalOrder instanceof Order
                        ? 'Menunggu Bayar • '.$record->pendingRenewalOrder->order_number
                        : '-')
                    ->color(static fn (MemberSubscription $record): string => $record->hasActivePendingOrder() ? 'warning' : 'gray'),
                TextColumn::make('expires_at')
                    ->label('Masa Berlaku')
                    ->dateTime('d M Y H:i')
                    ->placeholder('Tanpa Batas')
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('remaining_visits')
                    ->label(static fn (): string => MembershipUiContext::quotaLabel(self::resolveTenant()))
                    ->numeric()
                    ->placeholder('Unlimited')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable()
                    ->visible(static fn (): bool => MembershipUiContext::showQuotaColumn(self::resolveTenant())),
                TextColumn::make('total_visits_used')
                    ->label('Total Kunjungan')
                    ->numeric()
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable()
                    ->visible(static fn (): bool => MembershipUiContext::showCheckInFeatures(self::resolveTenant())),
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
                    ->label(static fn (): string => MembershipUiContext::packageModelLabel(self::resolveTenant()))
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
            ])
            ->toolbarActions([
                BulkAction::make('bulkGenerateRenewalInvoices')
                    ->label('Terbitkan Tagihan Perpanjangan')
                    ->icon(Heroicon::OutlinedDocumentDuplicate)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Terbitkan Tagihan Perpanjangan Massal')
                    ->modalDescription('Hanya member yang belum memiliki tagihan perpanjangan aktif yang akan diterbitkan tagihan baru.')
                    ->schema([
                        Toggle::make('send_whatsapp')
                            ->label('Kirim Link Tagihan via WhatsApp (Fonnte)')
                            ->default(true),
                    ])
                    ->deselectRecordsAfterCompletion()
                    ->action(static function (Collection $records, array $data): void {
                        /** @var User|null $user */
                        $user = Auth::user();
                        $sendWhatsapp = (bool) ($data['send_whatsapp'] ?? true);
                        $billingService = app(MembershipBillingService::class);
                        $created = 0;
                        $skipped = 0;

                        /** @var MemberSubscription $record */
                        foreach ($records as $record) {
                            $order = $billingService->generateRenewalInvoice(
                                membership: $record,
                                actor: $user,
                                sendWhatsapp: $sendWhatsapp,
                            );

                            if ($order instanceof Order) {
                                $created++;
                            } else {
                                $skipped++;
                            }
                        }

                        Notification::make()
                            ->title('Penerbitan tagihan massal selesai.')
                            ->body("{$created} tagihan baru diterbitkan, {$skipped} dilewati (sudah tertagih atau tidak memenuhi syarat).")
                            ->success()
                            ->send();
                    }),
            ]);
    }

    /**
     * Build the single-screen new member registration action with inline contact creation and /pay invoice generation.
     */
    public static function getRegisterNewMemberAction(): Action
    {
        return Action::make('registerNewMember')
            ->label('Daftar Member Baru')
            ->icon(Heroicon::OutlinedUserPlus)
            ->color('primary')
            ->modalHeading('Pendaftaran Member / Penghuni Baru')
            ->modalWidth('2xl')
            ->schema([
                Select::make('branch_id')
                    ->label('Cabang')
                    ->searchable()
                    ->required()
                    ->default(static function (): ?int {
                        $tenant = Filament::getTenant();

                        if (! $tenant instanceof Company) {
                            return null;
                        }

                        return Branch::query()
                            ->where('company_id', $tenant->getKey())
                            ->orderByDesc('is_main')
                            ->orderBy('id')
                            ->value('id');
                    })
                    ->options(static function (): array {
                        $tenant = Filament::getTenant();

                        if (! $tenant instanceof Company) {
                            return [];
                        }

                        return Branch::query()
                            ->where('company_id', $tenant->getKey())
                            ->orderByDesc('is_main')
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all();
                    }),
                Select::make('contact_id')
                    ->label('Pelanggan / Penghuni / Siswa')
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
                                $contact->getKey() => filled($contact->phone)
                                    ? sprintf('%s — %s', $contact->name, $contact->phone)
                                    : sprintf('%s (%s)', $contact->name, $contact->code),
                            ])
                            ->all();
                    })
                    ->createOptionModalHeading('Tambah Kontak Member Baru')
                    ->createOptionAction(static fn (Action $action): Action => $action
                        ->label('Tambah Kontak')
                        ->tooltip('Tambah Kontak Baru')
                        ->modalSubmitActionLabel('Simpan Kontak'))
                    ->createOptionForm([
                        TextInput::make('name')
                            ->label('Nama Lengkap')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('phone')
                            ->label('Nomor WhatsApp / HP')
                            ->tel()
                            ->required()
                            ->maxLength(30)
                            ->placeholder('08123456789'),
                        TextInput::make('email')
                            ->label('Email (Opsional)')
                            ->email()
                            ->nullable()
                            ->maxLength(255),
                        Textarea::make('notes')
                            ->label('Catatan / Alamat (Opsional)')
                            ->rows(2)
                            ->nullable(),
                    ])
                    ->createOptionUsing(static function (array $data): int {
                        $tenant = Filament::getTenant();

                        if (! $tenant instanceof Company) {
                            throw new DomainException('Tenant aktif tidak ditemukan.');
                        }

                        $data['is_member'] = true;
                        $contact = app(CreateQuickContactAction::class)->execute($tenant, $data);

                        return (int) $contact->getKey();
                    }),
                Select::make('membership_plan_id')
                    ->label('Paket / Layanan Membership')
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
                            ->mapWithKeys(static function (MembershipPlan $plan): array {
                                $quotaOrDuration = [];
                                if ($plan->usesDuration() && ($plan->duration_days ?? 0) > 0) {
                                    $quotaOrDuration[] = "{$plan->duration_days} hari";
                                }
                                if ($plan->usesVisitQuota() && ($plan->visit_quota ?? 0) > 0) {
                                    $quotaOrDuration[] = "{$plan->visit_quota} sesi";
                                }
                                $detail = $quotaOrDuration !== [] ? ' • '.implode(' + ', $quotaOrDuration) : '';

                                return [
                                    $plan->getKey() => sprintf(
                                        '%s — %s%s',
                                        $plan->name,
                                        MembershipLabels::formatRupiah((string) $plan->price),
                                        $detail,
                                    ),
                                ];
                            })
                            ->all();
                    }),
                TextInput::make('unit_label')
                    ->label(static fn (): string => MembershipUiContext::unitFieldLabel(self::resolveTenant()).' (Opsional)')
                    ->placeholder(static fn (): string => MembershipUiContext::unitFieldPlaceholder(self::resolveTenant()))
                    ->maxLength(100)
                    ->nullable()
                    ->visible(static fn (): bool => MembershipUiContext::showUnitField(self::resolveTenant())),
                DatePicker::make('start_date')
                    ->label('Tanggal Mulai Aktif')
                    ->native(false)
                    ->default(static fn () => now()->toDateString())
                    ->required(),
                DatePicker::make('due_date')
                    ->label('Jatuh Tempo Tagihan')
                    ->native(false)
                    ->default(static fn () => now()->addDays(7)->toDateString())
                    ->required(),
                Radio::make('payment_action')
                    ->label('Opsi Pembayaran Awal')
                    ->live()
                    ->required()
                    ->default('send_invoice')
                    ->options([
                        'send_invoice' => 'Buat Tagihan & Kirim Link /pay',
                        'paid_now_manual' => 'Catat Lunas Tunai / Transfer Manual Sekarang',
                    ]),
                Select::make('payment_method')
                    ->label('Metode Pembayaran Manual')
                    ->required(static fn (Get $get): bool => $get('payment_action') === 'paid_now_manual')
                    ->visible(static fn (Get $get): bool => $get('payment_action') === 'paid_now_manual')
                    ->default(PaymentMethod::Cash->value)
                    ->options([
                        PaymentMethod::Cash->value => 'Tunai (Cash)',
                        PaymentMethod::Transfer->value => 'Transfer Bank',
                        PaymentMethod::Qris->value => 'QRIS',
                    ]),
                Select::make('account_id')
                    ->label('Akun Kas / Bank Tujuan (Opsional)')
                    ->nullable()
                    ->visible(static function (Get $get): bool {
                        $tenant = Filament::getTenant();

                        return $get('payment_action') === 'paid_now_manual'
                            && $tenant instanceof Company
                            && $tenant->hasActiveModule('accounting');
                    })
                    ->options(static fn (): array => Account::query()
                        ->where('type', AccountType::Asset->value)
                        ->orderBy('code')
                        ->get()
                        ->mapWithKeys(static fn (Account $account): array => [
                            $account->getKey() => "{$account->code} - {$account->name}",
                        ])
                        ->all()),
                Toggle::make('send_whatsapp')
                    ->label('Kirim Link Tagihan via WhatsApp (Fonnte)')
                    ->default(true)
                    ->visible(static fn (Get $get): bool => $get('payment_action') === 'send_invoice'),
                Textarea::make('notes')
                    ->label('Catatan Pendaftaran (Opsional)')
                    ->rows(2)
                    ->nullable(),
            ])
            ->action(static function (array $data, Action $action): void {
                $tenant = Filament::getTenant();

                if (! $tenant instanceof Company) {
                    return;
                }

                /** @var User|null $actor */
                $actor = Auth::user();

                try {
                    $result = app(MembershipBillingService::class)->registerNewMember(
                        company: $tenant,
                        actor: $actor,
                        payload: $data,
                    );

                    /** @var MemberSubscription $membership */
                    $membership = $result['membership'];
                    /** @var Order $order */
                    $order = $result['order'];
                    $paymentUrl = $result['payment_url'];

                    $notification = Notification::make()
                        ->title("Pendaftaran {$membership->member_code} berhasil ({$order->order_number}).")
                        ->body("Status tagihan: {$order->payment_status->value}. Link bayar: {$paymentUrl}")
                        ->success()
                        ->persistent();

                    if (($data['payment_action'] ?? 'send_invoice') === 'send_invoice') {
                        $notification->actions([
                            Action::make('openPayLink')
                                ->label('Buka Link Bayar')
                                ->url($paymentUrl, shouldOpenInNewTab: true),
                        ]);
                    }

                    $notification->send();
                } catch (DomainException|InvalidArgumentException $exception) {
                    Notification::make()
                        ->title('Gagal mendaftarkan member baru')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    /**
     * Build the header action to batch-generate due renewal invoices for the active tenant.
     */
    public static function getGenerateDueRenewalsAction(): Action
    {
        return Action::make('generateDueRenewals')
            ->label('Terbitkan Tagihan Jatuh Tempo')
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Terbitkan Tagihan Perpanjangan Jatuh Tempo')
            ->modalDescription('Sistem akan menerbitkan tagihan perpanjangan untuk seluruh member aktif yang mendekati jatuh tempo atau kuota sesinya hampir habis (tanpa duplikasi).')
            ->schema([
                Toggle::make('send_whatsapp')
                    ->label('Kirim Link Tagihan via WhatsApp (Fonnte)')
                    ->default(true),
            ])
            ->action(static function (array $data): void {
                $tenant = Filament::getTenant();

                if (! $tenant instanceof Company) {
                    return;
                }

                /** @var User|null $actor */
                $actor = Auth::user();
                $sendWhatsapp = (bool) ($data['send_whatsapp'] ?? true);

                $summary = app(MembershipBillingService::class)->generateDueRenewalsForCompany(
                    company: $tenant,
                    actor: $actor,
                    sendWhatsapp: $sendWhatsapp,
                );

                Notification::make()
                    ->title('Penerbitan tagihan jatuh tempo selesai.')
                    ->body(sprintf(
                        'Tagihan baru: %d | Dilewati (sudah tertagih): %d | WA diproses: %d',
                        $summary['created_count'],
                        $summary['skipped_count'],
                        $summary['whatsapp_sent_count'],
                    ))
                    ->success()
                    ->send();
            });
    }

    /**
     * Build the legacy quick-enroll header action retained for direct activation workflows.
     */
    public static function getRegisterOrRenewAction(): Action
    {
        return Action::make('registerOrRenewMember')
            ->label(static fn (): string => MembershipUiContext::registerActionLabel(self::resolveTenant()))
            ->modalHeading(static fn (): string => MembershipUiContext::registerActionLabel(self::resolveTenant()))
            ->icon(Heroicon::OutlinedBolt)
            ->color('gray')
            ->schema([
                Select::make('contact_id')
                    ->label(static fn (): string => MembershipUiContext::memberContactLabel(self::resolveTenant()))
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
                    ->label(static fn (): string => MembershipUiContext::packageModelLabel(self::resolveTenant()))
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
                TextInput::make('unit_label')
                    ->label(static fn (): string => MembershipUiContext::unitFieldLabel(self::resolveTenant()))
                    ->placeholder(static fn (): string => MembershipUiContext::unitFieldPlaceholder(self::resolveTenant()))
                    ->maxLength(120)
                    ->nullable()
                    ->visible(static fn (): bool => MembershipUiContext::showUnitField(self::resolveTenant())),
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
                        ->title('Kontak atau paket tidak valid untuk tenant ini.')
                        ->danger()
                        ->send();

                    return;
                }

                $branchId = ! empty($data['branch_id']) ? (int) $data['branch_id'] : null;
                $quantity = max(1, (int) ($data['quantity'] ?? 1));
                $unitLabel = isset($data['unit_label']) && trim((string) $data['unit_label']) !== ''
                    ? trim((string) $data['unit_label'])
                    : null;

                try {
                    $subscription = app(MembershipSubscriptionService::class)->subscribeOrRenew(
                        contact: $contact,
                        plan: $plan,
                        branchId: $branchId,
                        orderId: null,
                        quantity: $quantity,
                    );

                    /** Persist optional room/class identifier to unit_label (and notes for backward compatibility). */
                    if ($unitLabel !== null) {
                        $subscription->unit_label = $unitLabel;
                        $subscription->notes = $unitLabel;
                        $subscription->save();
                    }

                    Notification::make()
                        ->title('Pendaftaran / perpanjangan berhasil diproses.')
                        ->body("Kode: {$subscription->member_code}")
                        ->success()
                        ->send();
                } catch (DomainException|InvalidArgumentException $exception) {
                    Notification::make()
                        ->title('Gagal memproses pendaftaran')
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
            Action::make('generateRenewalInvoice')
                ->label('Terbitkan Tagihan Perpanjangan')
                ->icon(Heroicon::OutlinedDocumentPlus)
                ->color('warning')
                ->visible(static fn (MemberSubscription $record): bool => $record->isEligibleForRenewal()
                    && ! $record->hasActivePendingOrder())
                ->modalHeading(static fn (MemberSubscription $record): string => 'Terbitkan Tagihan Perpanjangan — '.$record->member_code)
                ->schema([
                    Toggle::make('send_whatsapp')
                        ->label('Kirim Link Bayar via WhatsApp (Fonnte)')
                        ->default(true),
                ])
                ->action(static function (MemberSubscription $record, array $data): void {
                    /** @var User|null $actor */
                    $actor = Auth::user();
                    $sendWhatsapp = (bool) ($data['send_whatsapp'] ?? true);
                    $billingService = app(MembershipBillingService::class);
                    $order = $billingService->generateRenewalInvoice(
                        membership: $record,
                        actor: $actor,
                        sendWhatsapp: $sendWhatsapp,
                    );

                    if (! $order instanceof Order) {
                        Notification::make()
                            ->title('Tagihan perpanjangan sudah tersedia atau tidak memenuhi syarat.')
                            ->warning()
                            ->send();

                        return;
                    }

                    $company = $record->company ?? Company::query()->find($record->company_id);
                    $payUrl = $company instanceof Company
                        ? $billingService->buildPaymentUrl($company, $order)
                        : '';

                    $notification = Notification::make()
                        ->title("Tagihan perpanjangan {$order->order_number} diterbitkan.")
                        ->body($payUrl !== '' ? "Link bayar: {$payUrl}" : null)
                        ->success()
                        ->persistent();

                    if ($payUrl !== '') {
                        $notification->actions([
                            Action::make('openRenewalPayLink')
                                ->label('Buka Link Bayar')
                                ->url($payUrl, shouldOpenInNewTab: true),
                        ]);
                    }

                    $notification->send();
                }),

            Action::make('openPaymentLink')
                ->label('Salin / Buka Link Bayar')
                ->icon(Heroicon::OutlinedLink)
                ->color('gray')
                ->visible(static fn (MemberSubscription $record): bool => $record->hasActivePendingOrder()
                    && $record->pendingRenewalOrder instanceof Order)
                ->modalHeading(static fn (MemberSubscription $record): string => 'Link Pembayaran • '.($record->pendingRenewalOrder?->order_number ?? $record->member_code))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Tutup')
                ->modalContent(static function (MemberSubscription $record): View {
                    /** @var Order $order */
                    $order = $record->pendingRenewalOrder;
                    $company = $record->company ?? Company::query()->findOrFail($record->company_id);

                    return view('transaction::filament.partials.order-pay-link-modal', [
                        'orderNumber' => $order->order_number,
                        'formattedRemaining' => MembershipLabels::formatRupiah((string) $order->grand_total),
                        'payUrl' => app(MembershipBillingService::class)->buildPaymentUrl($company, $order),
                    ]);
                }),

            Action::make('resendRenewalWhatsApp')
                ->label('Kirim Ulang WA Tagihan')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('info')
                ->requiresConfirmation()
                ->visible(static fn (MemberSubscription $record): bool => $record->hasActivePendingOrder()
                    && $record->pendingRenewalOrder instanceof Order)
                ->action(static function (MemberSubscription $record): void {
                    /** @var Order|null $order */
                    $order = $record->pendingRenewalOrder;
                    $company = $record->company ?? Company::query()->find($record->company_id);

                    if (! $order instanceof Order || ! $company instanceof Company) {
                        return;
                    }

                    $log = app(MembershipBillingService::class)->sendBillingWhatsApp(
                        company: $company,
                        order: $order,
                        subscription: $record,
                        isRenewal: $order->renewal_for_membership_id !== null,
                        synchronous: true,
                    );

                    if ($log === null) {
                        Notification::make()
                            ->title('Nomor WhatsApp member belum tersedia.')
                            ->warning()
                            ->send();

                        return;
                    }

                    if ($log->status === WhatsAppLogStatus::Sent) {
                        Notification::make()
                            ->title("Link tagihan berhasil dikirim ulang ke {$log->recipient_phone}.")
                            ->success()
                            ->send();

                        return;
                    }

                    if ($log->status === WhatsAppLogStatus::Skipped) {
                        Notification::make()
                            ->title($log->error_message ?? 'Token Fonnte belum dikonfigurasi.')
                            ->warning()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title($log->error_message ?? 'Gagal mengirim ulang pesan WhatsApp.')
                        ->danger()
                        ->send();
                }),

            Action::make('manualCheckIn')
                ->label('Check-In Manual')
                ->icon(Heroicon::OutlinedArrowRightOnRectangle)
                ->color('success')
                ->visible(static fn (MemberSubscription $record): bool => MembershipUiContext::showCheckInFeatures(self::resolveTenant()) && $record->status === MembershipStatus::Active)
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
                ->visible(static fn (): bool => MembershipUiContext::showCheckInFeatures(self::resolveTenant()))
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

    /**
     * Resolve the active Filament tenant company safely when rendering UI components.
     */
    private static function resolveTenant(): ?Company
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company ? $tenant : null;
    }
}

