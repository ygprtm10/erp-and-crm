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
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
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
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Models\Account;
use Modules\Core\Actions\CreateQuickContactAction;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Support\TagFormHelper;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use Modules\Platform\Services\PaymentGatewayResolver;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentGatewayMode;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\CreateOrder;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\ListOrders;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\ViewOrder;
use Modules\Transaction\Filament\Resources\OrderResource\RelationManagers\OrderItemsRelationManager;
use Modules\Transaction\Filament\Resources\OrderResource\RelationManagers\OrderLogsRelationManager;
use Modules\Transaction\Filament\Resources\OrderResource\RelationManagers\OrderPaymentsRelationManager;
use Modules\Transaction\Livewire\PublicOrderPaymentPage;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Services\MidtransPaymentGeneratorService;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Modules\Transaction\Support\OrderUiContext;
use RuntimeException;
use UnitEnum;

/**
 * Tenant-scoped Kledo-style sales invoice and transaction resource with payment, Midtrans BYOG, and public /pay link actions.
 */
class OrderResource extends Resource
{
    use RequiresCompanyPermission;

    /**
     * Return the CompanyPermission required to view and manage sales invoices.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManageSalesBasic;
    }
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = Order::class;

    /**
     * Preserve the stable /orders route slug across navigation and plural labels.
     */
    protected static ?string $slug = 'orders';

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    /**
     * The sidebar navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Tagihan Penjualan';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Penjualan';

    /**
     * Sort order inside the Penjualan navigation group.
     */
    protected static ?int $navigationSort = 2;

    /**
     * Return the uniform Kledo plural resource title.
     */
    public static function getPluralModelLabel(): string
    {
        return 'Tagihan Penjualan';
    }

    /**
     * Return the singular model label for forms and actions.
     */
    public static function getModelLabel(): string
    {
        return 'Tagihan Penjualan';
    }

    /**
     * Eager load relations needed for list and detail rendering without N+1 queries.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with([
                'company',
                'branch',
                'contact',
                'posShift',
                'tags',
                'items.variant.product',
            ]);
    }

    /**
     * Allow all tenants to create sales invoices regardless of POS add-on status.
     */
    public static function canCreate(): bool
    {
        return parent::canCreate();
    }

    /**
     * Prevent direct raw record editing outside controlled service actions.
     */
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /**
     * Prevent deleting transaction records to preserve financial audit integrity.
     */
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * Define the sales invoice creation form supporting both goods and decimal service quantities.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Tagihan Penjualan')
                    ->columns(2)
                    ->schema([
                        Select::make('branch_id')
                            ->label('Cabang / Gudang')
                            ->required()
                            ->searchable()
                            ->preload()
                            ->default(static fn (): ?int => Branch::query()
                                ->orderByDesc('is_main')
                                ->orderBy('id')
                                ->value('id'))
                            ->options(static fn (): array => Branch::query()
                                ->orderByDesc('is_main')
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all()),
                        Select::make('contact_id')
                            ->label('Pelanggan / Kontak')
                            ->nullable()
                            ->searchable()
                            ->preload()
                            ->placeholder('Walk-in / Umum')
                            ->options(static fn (): array => Contact::query()
                                ->customers()
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->createOptionModalHeading('Tambah Kontak Baru')
                            ->createOptionAction(static fn (Action $action): Action => $action
                                ->label('Tambah Kontak')
                                ->tooltip('Tambah Kontak Baru')
                                ->modalSubmitActionLabel('Simpan Kontak'))
                            ->createOptionForm([
                                TextInput::make('name')
                                    ->label('Nama Pelanggan / Kontak')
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
                                    throw new DomainException('Tenant aktif tidak ditemukan untuk membuat kontak baru.');
                                }

                                $contact = app(CreateQuickContactAction::class)->execute($tenant, $data);

                                return (int) $contact->getKey();
                            }),
                        Select::make('channel')
                            ->label('Kanal Transaksi')
                            ->required()
                            ->default(OrderChannel::Invoice->value)
                            ->options(static function (): array {
                                $tenant = static::resolveTenantCompany();

                                return $tenant instanceof Company
                                    ? OrderUiContext::getAllowedChannels($tenant)
                                    : OrderUiContext::defaultChannelOptions();
                            }),
                        DatePicker::make('due_date')
                            ->label('Jatuh Tempo')
                            ->nullable()
                            ->default(static fn () => now()->addDays(7)->toDateString()),
                        TextInput::make('voucher_code')
                            ->label('Kode Voucher')
                            ->nullable()
                            ->maxLength(64),
                        TagFormHelper::makeTagSelect('tag_ids', 'Tag / Divisi'),
                        Textarea::make('notes')
                            ->label('Catatan Tagihan')
                            ->rows(2)
                            ->nullable()
                            ->columnSpanFull(),
                    ]),
                Section::make('Daftar Produk & Jasa')
                    ->schema([
                        Repeater::make('items')
                            ->label('Item Tagihan')
                            ->required()
                            ->minItems(1)
                            ->defaultItems(1)
                            ->columns(3)
                            ->schema([
                                Select::make('product_variant_id')
                                    ->label('Produk / Jasa')
                                    ->required()
                                    ->searchable()
                                    ->options(static fn (): array => ProductVariant::query()
                                        ->with('product')
                                        ->where('is_active', true)
                                        ->orderBy('id')
                                        ->get()
                                        ->mapWithKeys(static function (ProductVariant $variant): array {
                                            $productName = trim((string) ($variant->product?->name ?? ''));
                                            $variantName = trim((string) $variant->name);
                                            $label = $productName !== '' && $variantName !== ''
                                                ? "{$productName} - {$variantName}"
                                                : ($productName !== '' ? $productName : $variantName);
                                            $price = number_format((float) $variant->selling_price, 0, ',', '.');

                                            return [
                                                $variant->getKey() => "{$label} (Rp {$price} / {$variant->unit->value})",
                                            ];
                                        })
                                        ->all()),
                                TextInput::make('qty')
                                    ->label('Jumlah')
                                    ->numeric()
                                    ->required()
                                    ->default('1.00')
                                    ->minValue(0.01)
                                    ->step('0.01'),
                                TextInput::make('notes')
                                    ->label('Catatan Item')
                                    ->nullable()
                                    ->maxLength(255),
                            ]),
                    ]),
            ]);
    }

    /**
     * Define the read-only detail infolist schema for viewing a sales invoice or POS order.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Tagihan')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('order_number')
                            ->label('Nomor Tagihan')
                            ->badge(),
                        TextEntry::make('channel')
                            ->label('Kanal')
                            ->badge()
                            ->formatStateUsing(static fn (OrderChannel $state): string => OrderUiContext::formatChannelLabel($state))
                            ->color(static fn (OrderChannel $state): string => static::channelColor($state)),
                        TextEntry::make('branch.name')
                            ->label('Cabang / Gudang'),
                        TextEntry::make('order_status')
                            ->label('Status Transaksi')
                            ->badge()
                            ->formatStateUsing(static fn (OrderStatus $state): string => OrderUiContext::formatOrderStatusLabel($state))
                            ->color(static fn (OrderStatus $state): string => static::orderStatusColor($state)),
                        TextEntry::make('payment_status')
                            ->label('Status Pembayaran')
                            ->badge()
                            ->formatStateUsing(static fn (PaymentStatus $state): string => OrderUiContext::formatPaymentStatusLabel($state))
                            ->color(static fn (PaymentStatus $state): string => static::paymentStatusColor($state)),
                        TextEntry::make('contact.name')
                            ->label('Pelanggan')
                            ->placeholder('Walk-in'),
                        TextEntry::make('due_date')
                            ->label('Jatuh Tempo')
                            ->date()
                            ->placeholder('-'),
                        TextEntry::make('tags.name')
                            ->label('Tag / Divisi')
                            ->badge()
                            ->separator(',')
                            ->placeholder('-'),
                        TextEntry::make('posShift.id')
                            ->label('Shift Kasir')
                            ->formatStateUsing(static fn (?int $state, Order $record): string => $record->posShift !== null
                                ? '#'.$record->posShift->getKey().' ('.$record->posShift->opened_at?->format('d M Y H:i').')'
                                : '-')
                            ->visible(static fn (Order $record): bool => static::isPosUiVisibleForRecord($record)),
                        TextEntry::make('notes')
                            ->label('Catatan')
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ]),
                Section::make('Ringkasan Finansial')
                    ->columns(4)
                    ->schema([
                        TextEntry::make('subtotal')
                            ->label('Subtotal')
                            ->money('IDR'),
                        TextEntry::make('discount_total')
                            ->label('Total Diskon')
                            ->money('IDR'),
                        TextEntry::make('tax_total')
                            ->label('Pajak')
                            ->money('IDR'),
                        TextEntry::make('grand_total')
                            ->label('Total Tagihan')
                            ->money('IDR')
                            ->weight('bold'),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema, clean Kledo columns, filters, and workflow actions.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('order_number')
                    ->label('Nomor Tagihan')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('channel')
                    ->label('Kanal')
                    ->badge()
                    ->formatStateUsing(static fn (OrderChannel $state): string => OrderUiContext::formatChannelLabel($state))
                    ->color(static fn (OrderChannel $state): string => static::channelColor($state)),
                TextColumn::make('branch.name')
                    ->label('Cabang')
                    ->toggleable(),
                TextColumn::make('contact.name')
                    ->label('Pelanggan')
                    ->placeholder('Walk-in')
                    ->searchable(),
                TagFormHelper::makeTagsColumn(),
                TextColumn::make('pos_shift_id')
                    ->label('Shift Kasir')
                    ->formatStateUsing(static fn (?int $state): string => $state !== null ? '#'.$state : '-')
                    ->placeholder('-')
                    ->toggleable()
                    ->visible(static fn (): bool => static::canTenantUsePos()),
                TextColumn::make('order_status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (OrderStatus $state): string => OrderUiContext::formatOrderStatusLabel($state))
                    ->color(static fn (OrderStatus $state): string => static::orderStatusColor($state)),
                TextColumn::make('payment_status')
                    ->label('Pembayaran')
                    ->badge()
                    ->formatStateUsing(static fn (PaymentStatus $state): string => OrderUiContext::formatPaymentStatusLabel($state))
                    ->color(static fn (PaymentStatus $state): string => static::paymentStatusColor($state)),
                TextColumn::make('grand_total')
                    ->label('Total Tagihan')
                    ->money('IDR')
                    ->sortable(),
                TextColumn::make('due_date')
                    ->label('Jatuh Tempo')
                    ->date()
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label('Tanggal')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('channel')
                    ->label('Kanal')
                    ->options(static function (): array {
                        $tenant = static::resolveTenantCompany();

                        return $tenant instanceof Company
                            ? OrderUiContext::getAllowedChannels($tenant)
                            : OrderUiContext::defaultChannelOptions();
                    }),
                SelectFilter::make('order_status')
                    ->label('Status Transaksi')
                    ->options(static fn (): array => OrderUiContext::getAllowedOrderStatuses()),
                SelectFilter::make('payment_status')
                    ->label('Status Pembayaran')
                    ->options(collect(PaymentStatus::cases())->mapWithKeys(
                        static fn (PaymentStatus $status): array => [$status->value => OrderUiContext::formatPaymentStatusLabel($status)],
                    )->all()),
                TagFormHelper::makeTagFilter(),
                Filter::make('created_at')
                    ->label('Rentang Tanggal')
                    ->schema([
                        DatePicker::make('from')->label('Dari Tanggal'),
                        DatePicker::make('until')->label('Sampai Tanggal'),
                    ])
                    ->query(static function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['from'] ?? null,
                                static fn (Builder $builder, string $date): Builder => $builder->whereDate('created_at', '>=', $date),
                            )
                            ->when(
                                $data['until'] ?? null,
                                static fn (Builder $builder, string $date): Builder => $builder->whereDate('created_at', '<=', $date),
                            );
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    ...static::getWorkflowActions(),
                ])
                    ->label('Aksi')
                    ->tooltip('Aksi')
                    ->icon(Heroicon::OutlinedEllipsisVertical)
                    ->color('gray')
                    ->dropdownPlacement('bottom-end'),
            ]);
    }

    /**
     * Build shared workflow actions for manual payment recording, BYOG Midtrans, public /pay link, and cancellation.
     *
     * @return array<int, Action>
     */
    public static function getWorkflowActions(): array
    {
        return [
            Action::make('printPdf')
                ->label('Cetak PDF')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->url(static function (Order $record): string {
                    $companySlug = $record->company?->slug
                        ?? Company::query()->whereKey($record->company_id)->value('slug')
                        ?? Filament::getTenant()?->slug;

                    return route('transaction.print.order-pdf', [
                        'company' => $companySlug,
                        'orderId' => $record->getKey(),
                    ]);
                }, shouldOpenInNewTab: true),
            Action::make('printPosReceipt')
                ->label('Cetak Struk')
                ->icon(Heroicon::OutlinedReceiptPercent)
                ->color('info')
                ->visible(static fn (Order $record): bool => $record->channel === OrderChannel::Pos)
                ->url(static function (Order $record): string {
                    $companySlug = $record->company?->slug
                        ?? Company::query()->whereKey($record->company_id)->value('slug')
                        ?? Filament::getTenant()?->slug;

                    return route('transaction.print.pos-receipt', [
                        'company' => $companySlug,
                        'orderId' => $record->getKey(),
                        'width' => 80,
                    ]);
                }, shouldOpenInNewTab: true),
            Action::make('recordPayment')
                ->label('Catat Pembayaran')
                ->icon(Heroicon::OutlinedBanknotes)
                ->color('success')
                ->visible(static fn (Order $record): bool => $record->order_status !== OrderStatus::Cancelled
                    && ! in_array($record->payment_status, [PaymentStatus::Paid, PaymentStatus::Refunded], true))
                ->schema([
                    Select::make('payment_method')
                        ->label('Metode Pembayaran')
                        ->required()
                        ->default(PaymentMethod::Cash->value)
                        ->options([
                            PaymentMethod::Cash->value => 'Tunai (Cash)',
                            PaymentMethod::Qris->value => 'QRIS',
                            PaymentMethod::Va->value => 'Virtual Account',
                            PaymentMethod::Transfer->value => 'Transfer Bank',
                        ]),
                    Select::make('account_id')
                        ->label('Akun Kas / Bank')
                        ->nullable()
                        ->visible(static function (): bool {
                            $tenant = Filament::getTenant();

                            return $tenant instanceof Company && $tenant->hasActiveModule('accounting');
                        })
                        ->options(static fn (): array => Account::query()
                            ->where('type', AccountType::Asset->value)
                            ->orderBy('code')
                            ->get()
                            ->mapWithKeys(static fn (Account $account): array => [
                                $account->getKey() => "{$account->code} - {$account->name}",
                            ])
                            ->all()),
                    TextInput::make('amount')
                        ->label('Nominal Pembayaran')
                        ->numeric()
                        ->required()
                        ->minValue(0.01)
                        ->prefix('IDR')
                        ->default(static fn (Order $record): string => static::resolveRemainingBalance($record)),
                    Textarea::make('notes')
                        ->label('Catatan')
                        ->rows(2)
                        ->nullable(),
                ])
                ->action(function (Order $record, array $data, Action $action): void {
                    /** @var User|null $user */
                    $user = Auth::user();
                    $account = isset($data['account_id']) && $data['account_id'] !== null
                        ? Account::query()->where('type', AccountType::Asset->value)->find((int) $data['account_id'])
                        : null;

                    try {
                        app(OrderPaymentService::class)->recordManualPayment(
                            order: $record,
                            method: PaymentMethod::from((string) $data['payment_method']),
                            amount: (string) $data['amount'],
                            account: $account,
                            recordedBy: $user,
                            notes: $data['notes'] ?? null,
                        );

                        Notification::make()
                            ->title('Pembayaran berhasil dicatat.')
                            ->success()
                            ->send();
                    } catch (DomainException|InvalidArgumentException $exception) {
                        Notification::make()
                            ->title($exception->getMessage())
                            ->danger()
                            ->send();

                        $action->halt();
                    }
                }),
            Action::make('createMidtransPayment')
                ->label('Buat Pembayaran Online (Midtrans BYOG)')
                ->icon(Heroicon::OutlinedQrCode)
                ->color('primary')
                ->visible(static function (Order $record): bool {
                    if ($record->order_status === OrderStatus::Cancelled
                        || ! in_array($record->payment_status, [PaymentStatus::Unpaid, PaymentStatus::Partial], true)) {
                        return false;
                    }

                    $company = static::resolveRecordCompany($record);

                    return $company instanceof Company
                        && app(MidtransPaymentGeneratorService::class)->isAvailableForCompany($company);
                })
                ->schema([
                    Select::make('channel_type')
                        ->label('Channel Pembayaran')
                        ->required()
                        ->default(static fn (Order $record): string => static::resolveDefaultOnlineChannel($record))
                        ->options(static fn (Order $record): array => static::resolveOnlineChannelOptions($record)),
                    TextInput::make('amount')
                        ->label('Nominal Tagihan')
                        ->numeric()
                        ->required()
                        ->minValue(1)
                        ->prefix('IDR')
                        ->default(static fn (Order $record): string => static::resolveRemainingBalance($record)),
                ])
                ->action(function (Order $record, array $data, Action $action): void {
                    $generator = app(MidtransPaymentGeneratorService::class);
                    $channelType = (string) ($data['channel_type'] ?? 'snap');
                    $amount = (string) ($data['amount'] ?? '');

                    try {
                        $isSnapSelection = $channelType === 'snap' || str_starts_with($channelType, 'snap:') || $channelType === 'gopay';
                        $snapChannelSlug = match (true) {
                            str_starts_with($channelType, 'snap:') => substr($channelType, 5),
                            $channelType === 'gopay' => MidtransCoreChannel::Gopay->value,
                            default => null,
                        };

                        $payment = match (true) {
                            $isSnapSelection => $generator->generateSnapPayment($record, $amount, $snapChannelSlug),
                            $channelType === 'qris' => $generator->generateQrisPayment($record, $amount),
                            default => $generator->generateVirtualAccountPayment(
                                $record,
                                MidtransCoreChannel::from($channelType),
                                $amount,
                            ),
                        };

                        $formattedAmount = OrderUiContext::formatRupiah((string) $payment->amount);

                        if ($channelType === 'qris') {
                            $expiryLabel = $payment->expires_at?->format('d M Y H:i') ?? '-';
                            $notification = Notification::make()
                                ->title("QRIS Midtrans siap ({$formattedAmount})")
                                ->body("Referensi: {$payment->gateway_reference} | Berlaku hingga: {$expiryLabel} | QRIS: {$payment->qris_string}")
                                ->success()
                                ->persistent();

                            if ($payment->payment_url !== null && $payment->payment_url !== '') {
                                $notification->actions([
                                    Action::make('openQrCode')
                                        ->label('Buka Gambar QRIS')
                                        ->url($payment->payment_url, shouldOpenInNewTab: true),
                                ]);
                            }

                            $notification->send();

                            return;
                        }

                        if (! $isSnapSelection) {
                            $expiryLabel = $payment->expires_at?->format('d M Y H:i') ?? '-';
                            $bankLabel = strtoupper((string) ($payment->va_bank ?? 'VA'));

                            Notification::make()
                                ->title("{$bankLabel} Virtual Account siap ({$formattedAmount})")
                                ->body("No. VA: {$payment->va_number} | Referensi: {$payment->gateway_reference} | Berlaku hingga: {$expiryLabel}")
                                ->success()
                                ->persistent()
                                ->send();

                            return;
                        }

                        $notification = Notification::make()
                            ->title("Tautan Midtrans Snap siap ({$formattedAmount})")
                            ->body("Referensi: {$payment->gateway_reference} | Link: {$payment->payment_url}")
                            ->success()
                            ->persistent();

                        if ($payment->payment_url !== null && $payment->payment_url !== '') {
                            $notification->actions([
                                Action::make('openSnapLink')
                                    ->label('Buka Halaman Bayar')
                                    ->url($payment->payment_url, shouldOpenInNewTab: true),
                            ]);
                        }

                        $notification->send();
                    } catch (DomainException|InvalidArgumentException|RuntimeException $exception) {
                        Notification::make()
                            ->title($exception->getMessage())
                            ->danger()
                            ->send();

                        $action->halt();
                    }
                }),
            Action::make('syncMidtransStatus')
                ->label('Cek Status Midtrans')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('info')
                ->visible(static fn (Order $record): bool => $record->order_status !== OrderStatus::Cancelled
                    && $record->payments()
                        ->where('gateway_mode', PaymentGatewayMode::OwnMidtrans->value)
                        ->where('status', PaymentTransactionStatus::Pending->value)
                        ->exists())
                ->action(function (Order $record, Action $action): void {
                    $pendingPayment = Payment::query()
                        ->withoutGlobalScope('company')
                        ->where('company_id', $record->company_id)
                        ->where('order_id', $record->getKey())
                        ->where('gateway_mode', PaymentGatewayMode::OwnMidtrans->value)
                        ->where('status', PaymentTransactionStatus::Pending->value)
                        ->latest('id')
                        ->first();

                    if (! $pendingPayment instanceof Payment) {
                        Notification::make()
                            ->title('Tidak ada pembayaran Midtrans pending untuk disinkronkan.')
                            ->info()
                            ->send();

                        return;
                    }

                    try {
                        $syncedPayment = app(OrderPaymentService::class)->syncPaymentStatusFromMidtrans($pendingPayment);
                        $record->refresh();

                        if ($syncedPayment->status === PaymentTransactionStatus::Paid || $record->payment_status === PaymentStatus::Paid) {
                            Notification::make()
                                ->title("Pembayaran tagihan {$record->order_number} berhasil dikonfirmasi (Lunas).")
                                ->success()
                                ->send();

                            return;
                        }

                        if ($syncedPayment->status === PaymentTransactionStatus::Failed) {
                            Notification::make()
                                ->title("Pembayaran tagihan {$record->order_number} kedaluwarsa atau dibatalkan di Midtrans.")
                                ->danger()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title("Tagihan {$record->order_number} masih menunggu pembayaran di Midtrans.")
                            ->info()
                            ->send();
                    } catch (DomainException|InvalidArgumentException|RuntimeException $exception) {
                        Notification::make()
                            ->title($exception->getMessage())
                            ->danger()
                            ->send();

                        $action->halt();
                    }
                }),
            Action::make('copyPaymentLink')
                ->label('Salin Link Bayar & Konfirmasi')
                ->icon(Heroicon::OutlinedLink)
                ->color('gray')
                ->visible(static fn (Order $record): bool => $record->order_status !== OrderStatus::Cancelled
                    && in_array($record->payment_status, [PaymentStatus::Unpaid, PaymentStatus::Partial], true))
                ->modalHeading(static fn (Order $record): string => 'Link Pembayaran • '.$record->order_number)
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Tutup')
                ->modalContent(static function (Order $record): View {
                    $companySlug = $record->company?->slug
                        ?? Company::query()->whereKey($record->company_id)->value('slug')
                        ?? Filament::getTenant()?->slug;

                    $remaining = static::resolveRemainingBalance($record);

                    return view('transaction::filament.partials.order-pay-link-modal', [
                        'orderNumber' => $record->order_number,
                        'formattedRemaining' => OrderUiContext::formatRupiah($remaining),
                        'payUrl' => PublicOrderPaymentPage::getUrl([
                            'companySlug' => $companySlug,
                            'orderNumber' => $record->order_number,
                        ], panel: 'pay'),
                    ]);
                }),
            Action::make('createSalesReturn')
                ->label('Buat Retur')
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('warning')
                ->visible(static fn (Order $record): bool => $record->order_status !== OrderStatus::Cancelled)
                ->url(static fn (Order $record): string => SalesReturnResource::getUrl('create', ['order_id' => $record->getKey()])),
            Action::make('updateTags')
                ->label('Ubah Tag / Divisi')
                ->icon(Heroicon::OutlinedTag)
                ->color('gray')
                ->modalHeading(static fn (Order $record): string => 'Ubah Tag / Divisi • '.$record->order_number)
                ->modalSubmitActionLabel('Simpan Tag')
                ->schema([
                    TagFormHelper::makeTagSelect('tag_ids', 'Tag / Divisi')
                        ->default(static fn (Order $record): array => $record->tags()
                            ->withoutGlobalScope('company')
                            ->pluck('tags.id')
                            ->map(static fn (mixed $id): int => (int) $id)
                            ->all()),
                ])
                ->action(function (Order $record, array $data, Action $action): void {
                    try {
                        $record->syncCompanyTags((array) ($data['tag_ids'] ?? []));

                        Notification::make()
                            ->title('Tag / Divisi tagihan dan jurnal terkait berhasil diperbarui.')
                            ->success()
                            ->send();
                    } catch (InvalidArgumentException|DomainException $exception) {
                        Notification::make()
                            ->title($exception->getMessage())
                            ->danger()
                            ->send();

                        $action->halt();
                    }
                }),
            Action::make('cancelOrder')
                ->label('Batalkan Tagihan')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('Batalkan Tagihan')
                ->modalDescription('Tagihan yang dibatalkan tidak dapat diproses pembayarannya lagi.')
                ->visible(static fn (Order $record): bool => $record->order_status !== OrderStatus::Cancelled
                    && $record->order_status !== OrderStatus::Completed
                    && ! in_array($record->payment_status, [PaymentStatus::Paid, PaymentStatus::Refunded], true))
                ->schema([
                    Textarea::make('reason')
                        ->label('Alasan Pembatalan')
                        ->rows(2)
                        ->nullable(),
                ])
                ->action(function (Order $record, array $data, Action $action): void {
                    /** @var User|null $user */
                    $user = Auth::user();

                    try {
                        app(OrderCreationService::class)->cancelOrder(
                            order: $record,
                            actor: $user,
                            reason: $data['reason'] ?? null,
                        );

                        Notification::make()
                            ->title('Tagihan berhasil dibatalkan.')
                            ->warning()
                            ->send();
                    } catch (DomainException|InvalidArgumentException $exception) {
                        Notification::make()
                            ->title($exception->getMessage())
                            ->danger()
                            ->send();

                        $action->halt();
                    }
                }),
        ];
    }

    /**
     * Register read-only relation managers displayed on ViewOrder.
     *
     * @return array<int, class-string>
     */
    public static function getRelations(): array
    {
        return [
            OrderItemsRelationManager::class,
            OrderPaymentsRelationManager::class,
            OrderLogsRelationManager::class,
        ];
    }

    /**
     * Register pages belonging to the Order resource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
            'create' => CreateOrder::route('/create'),
            'view' => ViewOrder::route('/{record}'),
        ];
    }

    /**
     * Resolve selectable Direct-to-Channel Snap payment channels based on tenant BYOG configuration.
     *
     * @return array<string, string>
     */
    private static function resolveOnlineChannelOptions(Order $record): array
    {
        $company = $record->company ?? Company::query()->find($record->company_id);

        if (! $company instanceof Company) {
            return [];
        }

        $byogConfig = app(PaymentGatewayResolver::class)->resolveTenantByogConfig($company);

        if (! $byogConfig['is_own_midtrans']) {
            return [];
        }

        $enabledChannels = $byogConfig['enabled_channels'];
        $options = [
            'snap' => 'Semua Metode (Direct Midtrans Snap)',
        ];

        foreach (MidtransCoreChannel::cases() as $channel) {
            if (in_array($channel->value, $enabledChannels, true)) {
                $options['snap:'.$channel->value] = $channel->label();
            }
        }

        return $options;
    }

    /**
     * Resolve the default online channel slug for the order payment modal from tenant BYOG preferences.
     */
    private static function resolveDefaultOnlineChannel(Order $record): string
    {
        $options = static::resolveOnlineChannelOptions($record);

        if (array_key_exists('snap', $options)) {
            return 'snap';
        }

        return (string) (array_key_first($options) ?? 'snap');
    }

    /**
     * Compute the remaining unpaid balance for prefilling the manual payment modal.
     */
    private static function resolveRemainingBalance(Order $record): string
    {
        $paidTotal = '0.0000';
        $paidAmounts = $record->payments()
            ->withoutGlobalScope('company')
            ->where('status', PaymentTransactionStatus::Paid->value)
            ->pluck('amount');

        foreach ($paidAmounts as $amount) {
            $paidTotal = bcadd($paidTotal, (string) $amount, 4);
        }

        $settled = bcadd($paidTotal, (string) ($record->returned_credit_amount ?? '0.0000'), 4);
        $remaining = bcsub((string) $record->grand_total, $settled, 4);

        return bccomp($remaining, '0.0000', 4) > 0 ? $remaining : '0.0000';
    }

    /**
     * Resolve the active Filament tenant company when available.
     */
    private static function resolveTenantCompany(): ?Company
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company ? $tenant : null;
    }

    /**
     * Resolve the owning company for the given order record, preferring the active tenant instance.
     */
    private static function resolveRecordCompany(Order $record): ?Company
    {
        $tenant = static::resolveTenantCompany();

        if ($tenant instanceof Company && (int) $tenant->getKey() === (int) $record->company_id) {
            return $tenant;
        }

        return $record->company ?? Company::query()->find($record->company_id);
    }

    /**
     * Determine whether the active tenant has the POS module enabled.
     */
    private static function canTenantUsePos(): bool
    {
        $tenant = static::resolveTenantCompany();

        return $tenant instanceof Company && OrderUiContext::canUsePos($tenant);
    }

    /**
     * Determine whether POS-specific detail fields should be visible for the given order record.
     */
    private static function isPosUiVisibleForRecord(Order $record): bool
    {
        $company = static::resolveRecordCompany($record);

        return $company instanceof Company
            && OrderUiContext::canUsePos($company)
            && $record->channel === OrderChannel::Pos;
    }

    /**
     * Map OrderChannel enum values to Filament semantic badge colors.
     */
    private static function channelColor(OrderChannel $channel): string
    {
        return match ($channel) {
            OrderChannel::Pos => 'primary',
            OrderChannel::Invoice => 'warning',
        };
    }

    /**
     * Map OrderStatus enum values to Filament semantic badge colors.
     */
    private static function orderStatusColor(OrderStatus $status): string
    {
        return match ($status) {
            OrderStatus::Draft => 'gray',
            OrderStatus::Pending => 'warning',
            OrderStatus::Processing => 'info',
            OrderStatus::Completed => 'success',
            OrderStatus::Cancelled => 'danger',
        };
    }

    /**
     * Map PaymentStatus enum values to Filament semantic badge colors.
     */
    private static function paymentStatusColor(PaymentStatus $status): string
    {
        return match ($status) {
            PaymentStatus::Unpaid => 'danger',
            PaymentStatus::Partial => 'warning',
            PaymentStatus::Paid => 'success',
            PaymentStatus::Refunded => 'gray',
        };
    }
}
