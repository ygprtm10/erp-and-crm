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
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Models\Account;
use Modules\Core\Actions\CreateQuickContactAction;
use Modules\Core\Enums\ContactType;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Support\TagFormHelper;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use Modules\Transaction\Enums\PurchaseBillStatus;
use Modules\Transaction\Filament\Resources\PurchaseBillResource\Pages\CreatePurchaseBill;
use Modules\Transaction\Filament\Resources\PurchaseBillResource\Pages\ListPurchaseBills;
use Modules\Transaction\Filament\Resources\PurchaseBillResource\Pages\ViewPurchaseBill;
use Modules\Transaction\Filament\Resources\PurchaseBillResource\RelationManagers\PurchasePaymentsRelationManager;
use Modules\Transaction\Models\PurchaseBill;
use Modules\Transaction\Models\PurchasePayment;
use Modules\Transaction\Services\PurchaseBillService;
use Modules\Transaction\Support\OrderUiContext;
use UnitEnum;

/**
 * Tenant-scoped Accounts Payable Purchase Bill resource supporting conditional stock-in, AP journals, and supplier settlements.
 */
class PurchaseBillResource extends Resource
{
    use RequiresCompanyPermission;

    /**
     * Return the CompanyPermission required to view and create purchase bills.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManagePurchasing;
    }

    /**
     * Determine whether the authenticated user can record AP payments or cancel purchase bills.
     */
    public static function canManagePurchasePayments(): bool
    {
        $tenant = Filament::getTenant();
        $user = Auth::user();

        return $tenant instanceof Company
            && $user instanceof User
            && $user->hasCompanyPermission($tenant, CompanyPermission::RecordPurchasePayments);
    }
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = PurchaseBill::class;

    /**
     * Preserve a clean /purchase-bills route slug inside the tenant panel.
     */
    protected static ?string $slug = 'purchase-bills';

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCurrencyDollar;

    /**
     * The sidebar navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Tagihan Pembelian';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Pembelian';

    /**
     * Sort order inside the Pembelian navigation group.
     */
    protected static ?int $navigationSort = 2;

    /**
     * Return the Indonesian plural model label.
     */
    public static function getPluralModelLabel(): string
    {
        return 'Tagihan Pembelian';
    }

    /**
     * Return the Indonesian singular model label.
     */
    public static function getModelLabel(): string
    {
        return 'Tagihan Pembelian';
    }

    /**
     * Eager load relations to avoid N+1 queries on table and detail views.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['branch', 'contact', 'tags', 'items', 'purchaseOrder', 'expenseAccount']);
    }

    /**
     * Prevent direct raw editing after stock/journal posting to preserve AP integrity.
     */
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /**
     * Prevent raw deletion of Purchase Bills; use cancelBill action for audited reversal.
     */
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * Define the native Filament 5 form schema for recording a new Purchase Bill.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Tagihan Pembelian')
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
                            ->label('Supplier / Vendor')
                            ->required()
                            ->searchable()
                            ->preload()
                            ->placeholder('Pilih supplier atau tambah baru')
                            ->options(static fn (): array => Contact::query()
                                ->suppliers()
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->createOptionModalHeading('Tambah Supplier Baru')
                            ->createOptionAction(static fn (Action $action): Action => $action
                                ->label('+ Tambah Supplier')
                                ->tooltip('Tambah Supplier Baru')
                                ->modalSubmitActionLabel('Simpan Supplier'))
                            ->createOptionForm([
                                TextInput::make('name')
                                    ->label('Nama Supplier / Vendor')
                                    ->required()
                                    ->maxLength(255),
                                TextInput::make('phone')
                                    ->label('Nomor Telepon / WhatsApp')
                                    ->tel()
                                    ->nullable()
                                    ->maxLength(30),
                                TextInput::make('email')
                                    ->label('Email (Opsional)')
                                    ->email()
                                    ->nullable()
                                    ->maxLength(255),
                                Textarea::make('address')
                                    ->label('Alamat / Catatan (Opsional)')
                                    ->rows(2)
                                    ->nullable(),
                            ])
                            ->createOptionUsing(static function (array $data): int {
                                $tenant = Filament::getTenant();

                                if (! $tenant instanceof Company) {
                                    throw new DomainException('Tenant aktif tidak ditemukan untuk membuat supplier baru.');
                                }

                                $data['type'] = ContactType::Supplier->value;

                                return (int) app(CreateQuickContactAction::class)->execute($tenant, $data)->getKey();
                            }),
                        TextInput::make('supplier_invoice_number')
                            ->label('No. Faktur Supplier (Opsional)')
                            ->nullable()
                            ->maxLength(100),
                        Select::make('expense_account_id')
                            ->label('Akun Beban / Pembelian Non-Stok (Opsional)')
                            ->nullable()
                            ->searchable()
                            ->preload()
                            ->visible(static function (): bool {
                                $tenant = Filament::getTenant();

                                return $tenant instanceof Company && $tenant->hasActiveModule('accounting');
                            })
                            ->options(static fn (): array => Account::query()
                                ->where('type', AccountType::Expense->value)
                                ->orderBy('code')
                                ->get()
                                ->mapWithKeys(static fn (Account $account): array => [
                                    $account->getKey() => "{$account->code} - {$account->name}",
                                ])
                                ->all()),
                        DatePicker::make('bill_date')
                            ->label('Tanggal Tagihan')
                            ->required()
                            ->default(static fn () => now()->toDateString()),
                        DatePicker::make('due_date')
                            ->label('Tanggal Jatuh Tempo')
                            ->required()
                            ->default(static fn () => now()->addDays(14)->toDateString()),
                        TagFormHelper::makeTagSelect('tag_ids', 'Tag / Divisi')
                            ->columnSpanFull(),
                    ]),

                Section::make('Daftar Item Pembelian')
                    ->schema([
                        Repeater::make('items')
                            ->label('Item Barang / Jasa')
                            ->required()
                            ->minItems(1)
                            ->defaultItems(1)
                            ->columns(5)
                            ->live()
                            ->schema([
                                Select::make('product_variant_id')
                                    ->label('Produk Katalog (Opsional)')
                                    ->nullable()
                                    ->searchable()
                                    ->live()
                                    ->columnSpan(2)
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

                                            return [$variant->getKey() => "{$label} ({$variant->sku})"];
                                        })
                                        ->all())
                                    ->afterStateUpdated(static function (?string $state, Set $set): void {
                                        if ($state === null || $state === '') {
                                            return;
                                        }

                                        $variant = ProductVariant::query()->with('product')->find((int) $state);
                                        if ($variant instanceof ProductVariant) {
                                            $productName = trim((string) ($variant->product?->name ?? ''));
                                            $variantName = trim((string) $variant->name);
                                            $set('item_name', $variantName !== '' ? "{$productName} - {$variantName}" : $productName);
                                            $set('unit', $variant->unit->value);
                                            $set('unit_cost', bcadd((string) $variant->cost_price, '0', 2));
                                        }
                                    }),
                                TextInput::make('item_name')
                                    ->label('Nama Item')
                                    ->required()
                                    ->maxLength(255),
                                TextInput::make('quantity')
                                    ->label('Qty')
                                    ->numeric()
                                    ->required()
                                    ->default('1.00')
                                    ->minValue(0.01)
                                    ->step('0.01')
                                    ->live(onBlur: true),
                                TextInput::make('unit_cost')
                                    ->label('Harga Beli (IDR)')
                                    ->numeric()
                                    ->required()
                                    ->default('0.00')
                                    ->minValue(0)
                                    ->step('0.01')
                                    ->live(onBlur: true),
                            ]),
                    ]),

                Section::make('Ringkasan Harga & Catatan')
                    ->columns(3)
                    ->schema([
                        TextInput::make('discount_amount')
                            ->label('Diskon (IDR)')
                            ->numeric()
                            ->default('0.00')
                            ->minValue(0)
                            ->step('0.01')
                            ->live(onBlur: true),
                        TextInput::make('tax_amount')
                            ->label('Pajak / PPN Masukan (IDR)')
                            ->numeric()
                            ->default('0.00')
                            ->minValue(0)
                            ->step('0.01')
                            ->live(onBlur: true),
                        Placeholder::make('estimated_grand_total')
                            ->label('Grand Total Tagihan')
                            ->content(static function (Get $get): string {
                                $totals = static::computeLiveTotals(
                                    (array) ($get('items') ?? []),
                                    (string) ($get('discount_amount') ?? '0'),
                                    (string) ($get('tax_amount') ?? '0'),
                                );

                                return OrderUiContext::formatRupiah($totals['grand_total']);
                            }),
                        Textarea::make('notes')
                            ->label('Catatan')
                            ->rows(2)
                            ->nullable()
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Define the read-only detail infolist schema for viewing a PurchaseBill.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Detail Tagihan Pembelian')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('bill_number')->label('No. Tagihan')->badge(),
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->formatStateUsing(static fn (PurchaseBillStatus $state): string => $state->label())
                            ->color(static fn (PurchaseBillStatus $state): string => $state->color()),
                        TextEntry::make('contact.name')->label('Supplier / Vendor'),
                        TextEntry::make('branch.name')->label('Cabang / Gudang'),
                        TextEntry::make('supplier_invoice_number')->label('No. Faktur Supplier')->placeholder('-'),
                        TextEntry::make('purchaseOrder.po_number')->label('Referensi PO')->badge()->color('gray')->placeholder('-'),
                        TextEntry::make('bill_date')->label('Tanggal Tagihan')->date(),
                        TextEntry::make('due_date')
                            ->label('Jatuh Tempo')
                            ->date()
                            ->badge()
                            ->color(static fn (PurchaseBill $record): string => $record->isOverdue() ? 'danger' : 'gray'),
                        TextEntry::make('tags.name')->label('Tag / Divisi')->badge()->separator(',')->placeholder('-'),
                        TextEntry::make('notes')->label('Catatan')->placeholder('-')->columnSpanFull(),
                    ]),
                Section::make('Item Pembelian')
                    ->schema([
                        RepeatableEntry::make('items')
                            ->label('')
                            ->columns(4)
                            ->schema([
                                TextEntry::make('item_name')->label('Item'),
                                TextEntry::make('quantity')
                                    ->label('Qty')
                                    ->formatStateUsing(static fn (string $state, mixed $record): string => rtrim(rtrim($state, '0'), '.').' '.($record->unit ?? '')),
                                TextEntry::make('unit_cost')->label('Harga Beli')->money('IDR'),
                                TextEntry::make('subtotal')->label('Subtotal')->money('IDR'),
                            ]),
                    ]),
                Section::make('Ringkasan Utang')
                    ->columns(4)
                    ->schema([
                        TextEntry::make('subtotal')->label('Subtotal')->money('IDR'),
                        TextEntry::make('tax_amount')->label('Pajak')->money('IDR'),
                        TextEntry::make('grand_total')->label('Grand Total')->money('IDR')->weight('bold'),
                        TextEntry::make('remaining_amount')
                            ->label('Sisa Utang')
                            ->state(static fn (PurchaseBill $record): string => $record->remainingAmount())
                            ->money('IDR')
                            ->weight('bold'),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema and workflow actions for PurchaseBill records.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('bill_date', 'desc')
            ->columns([
                TextColumn::make('bill_number')->label('No. Tagihan')->badge()->searchable()->sortable(),
                TextColumn::make('contact.name')->label('Supplier')->searchable()->sortable(),
                TextColumn::make('bill_date')->label('Tanggal')->date()->sortable(),
                TextColumn::make('due_date')
                    ->label('Jatuh Tempo')
                    ->date()
                    ->badge()
                    ->color(static fn (PurchaseBill $record): string => $record->isOverdue() ? 'danger' : 'gray')
                    ->sortable(),
                TagFormHelper::makeTagsColumn(),
                TextColumn::make('grand_total')
                    ->label('Total')
                    ->money('IDR')
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('remaining_amount')
                    ->label('Sisa Utang')
                    ->state(static fn (PurchaseBill $record): string => $record->remainingAmount())
                    ->money('IDR')
                    ->extraAttributes(['class' => 'tabular-nums font-semibold']),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (PurchaseBillStatus $state): string => $state->label())
                    ->color(static fn (PurchaseBillStatus $state): string => $state->color()),
            ])
            ->filters([
                SelectFilter::make('status')->label('Status')->options(PurchaseBillStatus::options()),
                TagFormHelper::makeTagFilter(),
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
     * Build shared workflow actions for AP supplier payment recording, Tag editing, and bill cancellation.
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
                ->url(static function (PurchaseBill $record): string {
                    $companySlug = $record->company?->slug
                        ?? Company::query()->whereKey($record->company_id)->value('slug')
                        ?? Filament::getTenant()?->slug;

                    return route('transaction.print.purchase-bill-pdf', [
                        'company' => $companySlug,
                        'purchaseBillId' => $record->getKey(),
                    ]);
                }, shouldOpenInNewTab: true),
            Action::make('recordPayment')
                ->label('Catat Pembayaran')
                ->icon(Heroicon::OutlinedBanknotes)
                ->color('primary')
                ->visible(static fn (PurchaseBill $record): bool => static::canManagePurchasePayments()
                    && in_array($record->status, [PurchaseBillStatus::Unpaid, PurchaseBillStatus::Partial], true))
                ->modalHeading(static fn (PurchaseBill $record): string => 'Catat Pembayaran Utang • '.$record->bill_number)
                ->modalSubmitActionLabel('Simpan Pembayaran')
                ->schema([
                    DatePicker::make('payment_date')
                        ->label('Tanggal Bayar')
                        ->required()
                        ->default(static fn () => now()->toDateString()),
                    TextInput::make('amount')
                        ->label('Nominal Pembayaran')
                        ->numeric()
                        ->required()
                        ->minValue(0.01)
                        ->prefix('IDR')
                        ->default(static fn (PurchaseBill $record): string => bcadd($record->remainingAmount(), '0', 2)),
                    Select::make('payment_account_id')
                        ->label('Bayar Dari Akun Kas / Bank')
                        ->required(static function (): bool {
                            $tenant = Filament::getTenant();

                            return $tenant instanceof Company && $tenant->hasActiveModule('accounting');
                        })
                        ->visible(static function (): bool {
                            $tenant = Filament::getTenant();

                            return $tenant instanceof Company && $tenant->hasActiveModule('accounting');
                        })
                        ->searchable()
                        ->preload()
                        ->options(static fn (): array => Account::query()
                            ->where('is_cash_bank', true)
                            ->orderBy('code')
                            ->get()
                            ->mapWithKeys(static fn (Account $account): array => [
                                $account->getKey() => "{$account->code} - {$account->name}",
                            ])
                            ->all()),
                    Select::make('payment_method')
                        ->label('Metode Pembayaran')
                        ->required()
                        ->default('bank_transfer')
                        ->options(PurchasePayment::METHOD_OPTIONS),
                    TextInput::make('reference_number')
                        ->label('Nomor Referensi / Bukti Transfer (Opsional)')
                        ->nullable()
                        ->maxLength(100),
                    Textarea::make('notes')
                        ->label('Catatan')
                        ->rows(2)
                        ->nullable(),
                ])
                ->action(function (PurchaseBill $record, array $data, Action $action): void {
                    abort_unless(static::canManagePurchasePayments(), 403);

                    /** @var User|null $actor */
                    $actor = Auth::user();

                    try {
                        app(PurchaseBillService::class)->recordPayment($record, $actor, $data);

                        Notification::make()
                            ->title('Pembayaran utang berhasil dicatat.')
                            ->success()
                            ->send();
                    } catch (DomainException|InvalidArgumentException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();
                        $action->halt();
                    }
                }),
            Action::make('createPurchaseReturn')
                ->label('Buat Retur')
                ->icon(Heroicon::OutlinedArrowUturnRight)
                ->color('warning')
                ->visible(static fn (PurchaseBill $record): bool => $record->status !== PurchaseBillStatus::Cancelled)
                ->url(static fn (PurchaseBill $record): string => PurchaseReturnResource::getUrl('create', ['purchase_bill_id' => $record->getKey()])),
            Action::make('updateTags')
                ->label('Ubah Tag / Divisi')
                ->icon(Heroicon::OutlinedTag)
                ->color('gray')
                ->modalHeading(static fn (PurchaseBill $record): string => 'Ubah Tag / Divisi • '.$record->bill_number)
                ->modalSubmitActionLabel('Simpan Tag')
                ->schema([
                    TagFormHelper::makeTagSelect('tag_ids', 'Tag / Divisi')
                        ->default(static fn (PurchaseBill $record): array => $record->tags()
                            ->withoutGlobalScope('company')
                            ->pluck('tags.id')
                            ->map(static fn (mixed $id): int => (int) $id)
                            ->all()),
                ])
                ->action(function (PurchaseBill $record, array $data, Action $action): void {
                    try {
                        $record->syncCompanyTags((array) ($data['tag_ids'] ?? []));

                        Notification::make()
                            ->title('Tag / Divisi tagihan pembelian dan jurnal terkait berhasil diperbarui.')
                            ->success()
                            ->send();
                    } catch (InvalidArgumentException|DomainException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();
                        $action->halt();
                    }
                }),
            Action::make('cancelBill')
                ->label('Batalkan Tagihan')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('Batalkan Tagihan Pembelian')
                ->modalDescription('Jurnal utang usaha akan dibalik otomatis (void) dan stok masuk dari tagihan ini akan dikurangi kembali secara aman.')
                ->visible(static fn (PurchaseBill $record): bool => static::canManagePurchasePayments()
                    && $record->status === PurchaseBillStatus::Unpaid
                    && bccomp((string) $record->paid_amount, '0.0000', 4) === 0)
                ->schema([
                    Textarea::make('reason')
                        ->label('Alasan Pembatalan')
                        ->rows(2)
                        ->nullable(),
                ])
                ->action(function (PurchaseBill $record, array $data, Action $action): void {
                    abort_unless(static::canManagePurchasePayments(), 403);

                    /** @var User|null $actor */
                    $actor = Auth::user();

                    try {
                        app(PurchaseBillService::class)->cancelBill($record, $actor, $data['reason'] ?? null);

                        Notification::make()->title('Tagihan pembelian berhasil dibatalkan.')->warning()->send();
                    } catch (DomainException|InvalidArgumentException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();
                        $action->halt();
                    }
                }),
        ];
    }

    /**
     * Register the supplier payments relation manager on ViewPurchaseBill.
     *
     * @return array<int, class-string>
     */
    public static function getRelations(): array
    {
        return [
            PurchasePaymentsRelationManager::class,
        ];
    }

    /**
     * Register Filament pages belonging to PurchaseBillResource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListPurchaseBills::route('/'),
            'create' => CreatePurchaseBill::route('/create'),
            'view' => ViewPurchaseBill::route('/{record}'),
        ];
    }

    /**
     * Compute live preview totals safely using bcmath without throwing on partial user input.
     *
     * @param  array<int|string, mixed>  $items
     * @return array{subtotal: string, discount_amount: string, tax_amount: string, grand_total: string}
     */
    private static function computeLiveTotals(array $items, string $discount, string $tax): array
    {
        $sanitized = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $qtyRaw = trim((string) ($item['quantity'] ?? '0'));
            $costRaw = trim((string) ($item['unit_cost'] ?? '0'));
            $sanitized[] = [
                'quantity' => is_numeric($qtyRaw) && bccomp(bcadd($qtyRaw, '0', 4), '0.0000', 4) >= 0 ? $qtyRaw : '0',
                'unit_cost' => is_numeric($costRaw) && bccomp(bcadd($costRaw, '0', 4), '0.0000', 4) >= 0 ? $costRaw : '0',
            ];
        }

        $safeDiscount = is_numeric(trim($discount)) && bccomp(bcadd(trim($discount), '0', 4), '0.0000', 4) >= 0 ? trim($discount) : '0';
        $safeTax = is_numeric(trim($tax)) && bccomp(bcadd(trim($tax), '0', 4), '0.0000', 4) >= 0 ? trim($tax) : '0';

        return app(PurchaseBillService::class)->calculateTotals($sanitized, $safeDiscount, $safeTax);
    }
}

