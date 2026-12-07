<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources;

use App\Models\Company;
use App\Models\User;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Models\Account;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Filament\Resources\PaymentVerificationResource\Pages\ListPaymentVerifications;
use Modules\Transaction\Filament\Resources\PaymentVerificationResource\Pages\ViewPaymentVerification;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Services\OrderPaymentService;
use Modules\Transaction\Support\OrderUiContext;
use UnitEnum;

/**
 * Tenant-scoped resource for reviewing, approving, and rejecting customer manual payment proofs.
 */
class PaymentVerificationResource extends Resource
{
    use RequiresCompanyPermission;

    /**
     * Return the CompanyPermission required to verify customer manual payment proofs.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManageSalesBasic;
    }
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = Payment::class;

    /**
     * Explicit route slug inside the tenant panel.
     */
    protected static ?string $slug = 'payment-verifications';

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Verifikasi Pembayaran';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Penjualan';

    /**
     * Sort order inside the Penjualan navigation group.
     */
    protected static ?int $navigationSort = 4;

    /**
     * Display singular model label in UI headings.
     */
    protected static ?string $modelLabel = 'Verifikasi Pembayaran';

    /**
     * Display plural model label in UI headings.
     */
    protected static ?string $pluralModelLabel = 'Verifikasi Pembayaran';

    /**
     * Prevent creating proof records manually inside this verification queue.
     */
    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Prevent editing immutable payment verification records.
     */
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /**
     * Prevent deleting audit payment verification records.
     */
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * Display the live count of waiting_verification payments for the active tenant as a navigation badge.
     */
    public static function getNavigationBadge(): ?string
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return null;
        }

        $pendingCount = static::getEloquentQuery()
            ->where('company_id', $tenant->getKey())
            ->where('status', PaymentTransactionStatus::WaitingVerification->value)
            ->count();

        return $pendingCount > 0 ? (string) $pendingCount : null;
    }

    /**
     * Highlight pending manual verification badges with a warning color.
     */
    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /**
     * Scope the resource query to manual proof submissions and eager-load related models.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['order.contact', 'manualPaymentMethod', 'account', 'verifier'])
            ->where(static function (Builder $query): void {
                $query->whereNotNull('proof_image_path')
                    ->orWhereIn('status', [
                        PaymentTransactionStatus::WaitingVerification->value,
                        PaymentTransactionStatus::Rejected->value,
                    ]);
            });
    }

    /**
     * Define the detailed infolist schema for viewing a single manual payment proof submission.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Detail Bukti Pembayaran')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('order.order_number')
                            ->label('Nomor Pesanan'),
                        TextEntry::make('order.contact.name')
                            ->label('Pelanggan')
                            ->placeholder('Walk-in / Tamu'),
                        TextEntry::make('manualPaymentMethod.label')
                            ->label('Metode Tujuan')
                            ->placeholder('-'),
                        TextEntry::make('amount')
                            ->label('Nominal')
                            ->money('IDR'),
                        TextEntry::make('sender_name')
                            ->label('Nama Pengirim')
                            ->placeholder('-'),
                        TextEntry::make('proof_uploaded_at')
                            ->label('Waktu Unggah')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('status')
                            ->label('Status Verifikasi')
                            ->badge()
                            ->formatStateUsing(static fn (PaymentTransactionStatus $state): string => static::statusLabel($state))
                            ->color(static fn (PaymentTransactionStatus $state): string => static::statusColor($state)),
                        TextEntry::make('verified_at')
                            ->label('Waktu Verifikasi')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('sender_note')
                            ->label('Catatan Pengirim')
                            ->placeholder('-')
                            ->columnSpanFull(),
                        TextEntry::make('rejection_reason')
                            ->label('Alasan Penolakan')
                            ->placeholder('-')
                            ->columnSpanFull(),
                        ImageEntry::make('proof_image_path')
                            ->label('Gambar Bukti Pembayaran')
                            ->disk('public')
                            ->checkFileExistence(false)
                            ->imageHeight(320)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Define the manual payment verification queue table with proof preview and approve/reject actions.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('order.order_number')
                    ->label('No. Order')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('order.contact.name')
                    ->label('Pelanggan')
                    ->placeholder('Walk-in / Tamu')
                    ->searchable(),
                TextColumn::make('manualPaymentMethod.label')
                    ->label('Metode Tujuan')
                    ->placeholder('-')
                    ->description(static fn (Payment $record): ?string => $record->manualPaymentMethod?->type === ManualPaymentMethodType::QrisStatic
                        ? 'QRIS Statis'
                        : $record->manualPaymentMethod?->bank_name),
                TextColumn::make('sender_name')
                    ->label('Pengirim')
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('amount')
                    ->label('Nominal')
                    ->money('IDR')
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('proof_uploaded_at')
                    ->label('Waktu Unggah')
                    ->dateTime()
                    ->placeholder('-')
                    ->sortable(),
                ImageColumn::make('proof_image_path')
                    ->label('Bukti')
                    ->disk('public')
                    ->checkFileExistence(false)
                    ->imageHeight(44),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (PaymentTransactionStatus $state): string => static::statusLabel($state))
                    ->color(static fn (PaymentTransactionStatus $state): string => static::statusColor($state)),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status Verifikasi')
                    ->options([
                        PaymentTransactionStatus::WaitingVerification->value => 'Menunggu Verifikasi',
                        PaymentTransactionStatus::Paid->value => 'Disetujui (Lunas)',
                        PaymentTransactionStatus::Rejected->value => 'Ditolak',
                    ]),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    static::makeViewProofAction(),
                    static::makeApprovePaymentAction(),
                    static::makeRejectPaymentAction(),
                ])
                    ->label('Aksi')
                    ->tooltip('Aksi')
                    ->icon(Heroicon::OutlinedEllipsisVertical)
                    ->color('gray')
                    ->dropdownPlacement('bottom-end'),
            ]);
    }

    /**
     * Register pages belonging to the PaymentVerification resource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListPaymentVerifications::route('/'),
            'view' => ViewPaymentVerification::route('/{record}'),
        ];
    }

    /**
     * Build the modal action to preview the full uploaded payment proof image and sender notes.
     */
    public static function makeViewProofAction(): Action
    {
        return Action::make('viewProof')
            ->label('Lihat Bukti Pembayaran')
            ->icon(Heroicon::OutlinedPhoto)
            ->color('gray')
            ->visible(static fn (Payment $record): bool => filled($record->proof_image_path))
            ->modalHeading(static fn (Payment $record): string => 'Bukti Pembayaran • '.($record->order?->order_number ?? '#'.$record->getKey()))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Tutup')
            ->modalContent(static fn (Payment $record): View => view('transaction::filament.partials.payment-proof-modal', [
                'proof' => static::buildProofPayload($record),
            ]));
    }

    /**
     * Build the approval action calling OrderPaymentService::approveManualPayment().
     */
    public static function makeApprovePaymentAction(): Action
    {
        return Action::make('approvePayment')
            ->label('Konfirmasi & Setujui')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(static fn (Payment $record): bool => $record->status === PaymentTransactionStatus::WaitingVerification)
            ->requiresConfirmation()
            ->modalHeading('Konfirmasi & Setujui Pembayaran?')
            ->modalDescription('Pastikan mutasi masuk pada rekening atau QRIS usaha Anda sudah sesuai dengan nominal pada bukti transfer ini.')
            ->schema([
                Select::make('account_id')
                    ->label('Akun Kas / Bank Buku Besar')
                    ->nullable()
                    ->default(static fn (Payment $record): ?int => $record->account_id ?? $record->manualPaymentMethod?->accounting_account_id)
                    ->visible(static function (): bool {
                        $tenant = Filament::getTenant();

                        return $tenant instanceof Company && $tenant->hasActiveModule('accounting');
                    })
                    ->options(static fn (): array => Account::query()
                        ->where('company_id', Filament::getTenant()?->getKey())
                        ->where('type', AccountType::Asset->value)
                        ->orderBy('code')
                        ->get()
                        ->mapWithKeys(static fn (Account $account): array => [
                            $account->getKey() => "{$account->code} - {$account->name}",
                        ])
                        ->all()),
            ])
            ->action(static function (Payment $record, array $data, Action $action): void {
                /** @var User|null $user */
                $user = Auth::user();
                $tenant = Filament::getTenant();

                if (! $user instanceof User || ! $tenant instanceof Company || (int) $record->company_id !== (int) $tenant->getKey()) {
                    Notification::make()
                        ->title('Akses verifikasi tidak valid untuk tenant ini.')
                        ->danger()
                        ->send();
                    $action->halt();

                    return;
                }

                $overrideAccountId = isset($data['account_id']) && $data['account_id'] !== null && $data['account_id'] !== ''
                    ? (int) $data['account_id']
                    : null;

                try {
                    app(OrderPaymentService::class)->approveManualPayment($record, $user, $overrideAccountId);

                    Notification::make()
                        ->title('Pembayaran disetujui dan status pesanan diperbarui.')
                        ->success()
                        ->send();
                } catch (DomainException|InvalidArgumentException $exception) {
                    Notification::make()
                        ->title($exception->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    /**
     * Build the rejection action calling OrderPaymentService::rejectManualPayment().
     */
    public static function makeRejectPaymentAction(): Action
    {
        return Action::make('rejectPayment')
            ->label('Tolak Pembayaran')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(static fn (Payment $record): bool => $record->status === PaymentTransactionStatus::WaitingVerification)
            ->modalHeading('Tolak Bukti Pembayaran')
            ->modalDescription('Berikan alasan penolakan yang jelas agar pelanggan dapat mengunggah ulang bukti pembayaran yang benar.')
            ->schema([
                Textarea::make('rejection_reason')
                    ->label('Alasan Penolakan')
                    ->required()
                    ->maxLength(500)
                    ->rows(3)
                    ->placeholder('Misal: Nominal transfer kurang atau bukti transfer tidak terbaca.'),
            ])
            ->action(static function (Payment $record, array $data, Action $action): void {
                /** @var User|null $user */
                $user = Auth::user();
                $tenant = Filament::getTenant();

                if (! $user instanceof User || ! $tenant instanceof Company || (int) $record->company_id !== (int) $tenant->getKey()) {
                    Notification::make()
                        ->title('Akses penolakan tidak valid untuk tenant ini.')
                        ->danger()
                        ->send();
                    $action->halt();

                    return;
                }

                try {
                    app(OrderPaymentService::class)->rejectManualPayment(
                        $record,
                        $user,
                        (string) ($data['rejection_reason'] ?? ''),
                    );

                    Notification::make()
                        ->title('Bukti pembayaran ditolak.')
                        ->warning()
                        ->send();
                } catch (DomainException|InvalidArgumentException $exception) {
                    Notification::make()
                        ->title($exception->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    /**
     * Build a pre-formatted proof payload for modal inspection without embedding PHP in Blade.
     *
     * @return array{
     *     order_number: string,
     *     formatted_amount: string,
     *     method_label: string,
     *     method_detail: string,
     *     sender_name: string,
     *     sender_note: string,
     *     uploaded_at_label: string,
     *     status_label: string,
     *     status_color: string,
     *     rejection_reason: string,
     *     proof_url: string
     * }
     */
    public static function buildProofPayload(Payment $record): array
    {
        $method = $record->manualPaymentMethod;
        $methodDetail = '';

        if ($method !== null) {
            $methodDetail = $method->type === ManualPaymentMethodType::QrisStatic
                ? ($method->qris_nmid ? 'QRIS Statis • NMID: '.$method->qris_nmid : 'QRIS Statis • '.$method->account_holder)
                : trim(($method->bank_name ?? '').' '.($method->account_number ?? '').' • '.$method->account_holder);
        }

        return [
            'order_number' => (string) ($record->order?->order_number ?? '#'.$record->getKey()),
            'formatted_amount' => 'Rp '.number_format((float) $record->amount, 0, ',', '.'),
            'method_label' => (string) ($method?->label ?? strtoupper($record->payment_method->value)),
            'method_detail' => $methodDetail,
            'sender_name' => (string) ($record->sender_name ?? '-'),
            'sender_note' => (string) ($record->sender_note ?? ''),
            'uploaded_at_label' => $record->proof_uploaded_at?->format('d M Y H:i') ?? '-',
            'status_label' => static::statusLabel($record->status),
            'status_color' => static::statusColor($record->status),
            'rejection_reason' => (string) ($record->rejection_reason ?? ''),
            'proof_url' => filled($record->proof_image_path)
                ? Storage::disk('public')->url((string) $record->proof_image_path)
                : '',
        ];
    }

    /**
     * Format PaymentTransactionStatus enum values into readable verification labels.
     */
    public static function statusLabel(PaymentTransactionStatus $status): string
    {
        return match ($status) {
            PaymentTransactionStatus::WaitingVerification => 'Menunggu Verifikasi',
            PaymentTransactionStatus::Paid => 'Disetujui (Lunas)',
            PaymentTransactionStatus::Rejected => 'Ditolak',
            PaymentTransactionStatus::Pending => 'Menunggu Pembayaran',
            PaymentTransactionStatus::Failed => 'Gagal',
            PaymentTransactionStatus::Refunded => 'Refund',
        };
    }

    /**
     * Map PaymentTransactionStatus enum values to semantic Filament badge colors.
     */
    public static function statusColor(PaymentTransactionStatus $status): string
    {
        return match ($status) {
            PaymentTransactionStatus::Paid => 'success',
            PaymentTransactionStatus::Pending, PaymentTransactionStatus::WaitingVerification => 'warning',
            PaymentTransactionStatus::Failed, PaymentTransactionStatus::Rejected => 'danger',
            PaymentTransactionStatus::Refunded => 'gray',
        };
    }
}

