<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources;

use App\Models\Company;
use App\Models\User;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Modules\Core\Actions\CreateQuickContactAction;
use Modules\Core\Enums\ContactType;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Support\TagFormHelper;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use Modules\Transaction\Enums\PurchaseOrderStatus;
use Modules\Transaction\Filament\Resources\PurchaseOrderResource\Pages\CreatePurchaseOrder;
use Modules\Transaction\Filament\Resources\PurchaseOrderResource\Pages\EditPurchaseOrder;
use Modules\Transaction\Filament\Resources\PurchaseOrderResource\Pages\ListPurchaseOrders;
use Modules\Transaction\Filament\Resources\PurchaseOrderResource\Pages\ViewPurchaseOrder;
use Modules\Transaction\Models\PurchaseOrder;
use Modules\Transaction\Services\PurchaseBillService;
use Modules\Transaction\Services\PurchaseOrderService;
use Modules\Transaction\Support\OrderUiContext;
use UnitEnum;

/**
 * Tenant-scoped Kledo-style Purchase Order resource with inline supplier creation and 1-click conversion to Purchase Bills.
 */
class PurchaseOrderResource extends Resource
{
    use RequiresCompanyPermission;

    /**
     * Return the CompanyPermission required to view and manage purchase orders.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManagePurchasing;
    }
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = PurchaseOrder::class;

    /**
     * Preserve a clean /purchase-orders slug inside the tenant panel.
     */
    protected static ?string $slug = 'purchase-orders';

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    /**
     * The sidebar navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Pesanan Pembelian';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Pembelian';

    /**
     * Sort order inside the Pembelian navigation group.
     */
    protected static ?int $navigationSort = 1;

    /**
     * Return the Indonesian plural model label.
     */
    public static function getPluralModelLabel(): string
    {
        return 'Pesanan Pembelian';
    }

    /**
     * Return the Indonesian singular model label.
     */
    public static function getModelLabel(): string
    {
        return 'Pesanan Pembelian';
    }

    /**
     * Eager load relations to avoid N+1 queries on table and detail views.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['branch', 'contact', 'tags', 'items', 'convertedBill']);
    }

    /**
     * Allow editing only when the Purchase Order is still open (Draft or Sent).
     */
    public static function canEdit(Model $record): bool
    {
        if (! $record instanceof PurchaseOrder || ! $record->status->canConvert()) {
            return false;
        }

        return parent::canEdit($record);
    }

    /**
     * Prevent deleting converted Purchase Orders to preserve AP audit traceability.
     */
    public static function canDelete(Model $record): bool
    {
        if (! $record instanceof PurchaseOrder || $record->status === PurchaseOrderStatus::Converted) {
            return false;
        }

        return parent::canDelete($record);
    }

    /**
     * Define the native Filament 5 form schema for Purchase Orders.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Pesanan Pembelian (PO)')
                    ->columns(2)
                    ->schema([
                        Select::make('branch_id')
                            ->label('Cabang / Gudang Tujuan')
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
                        DatePicker::make('po_date')
                            ->label('Tanggal PO')
                            ->required()
                            ->default(static fn () => now()->toDateString()),
                        DatePicker::make('expected_date')
                            ->label('Estimasi Tiba')
                            ->nullable()
                            ->default(static fn () => now()->addDays(7)->toDateString()),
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
                            ->label('Estimasi Grand Total')
                            ->content(static function (Get $get): string {
                                $totals = static::computeLiveTotals(
                                    (array) ($get('items') ?? []),
                                    (string) ($get('discount_amount') ?? '0'),
                                    (string) ($get('tax_amount') ?? '0'),
                                );

                                return OrderUiContext::formatRupiah($totals['grand_total']);
                            }),
                        Textarea::make('notes')
                            ->label('Catatan PO')
                            ->rows(2)
                            ->nullable()
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Define the read-only detail infolist schema for viewing a PurchaseOrder.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Detail Pesanan Pembelian')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('po_number')->label('No. PO')->badge(),
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->formatStateUsing(static fn (PurchaseOrderStatus $state): string => $state->label())
                            ->color(static fn (PurchaseOrderStatus $state): string => $state->color()),
                        TextEntry::make('branch.name')->label('Cabang / Gudang'),
                        TextEntry::make('contact.name')->label('Supplier / Vendor'),
                        TextEntry::make('po_date')->label('Tanggal PO')->date(),
                        TextEntry::make('expected_date')->label('Estimasi Tiba')->date()->placeholder('-'),
                        TextEntry::make('tags.name')->label('Tag / Divisi')->badge()->separator(',')->placeholder('-'),
                        TextEntry::make('convertedBill.bill_number')->label('Tagihan Hasil Konversi')->badge()->color('success')->placeholder('-'),
                        TextEntry::make('notes')->label('Catatan')->placeholder('-')->columnSpanFull(),
                    ]),
                Section::make('Item Pesanan Pembelian')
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
                Section::make('Ringkasan Finansial')
                    ->columns(4)
                    ->schema([
                        TextEntry::make('subtotal')->label('Subtotal')->money('IDR'),
                        TextEntry::make('discount_amount')->label('Diskon')->money('IDR'),
                        TextEntry::make('tax_amount')->label('Pajak')->money('IDR'),
                        TextEntry::make('grand_total')->label('Grand Total')->money('IDR')->weight('bold'),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema and workflow actions for PurchaseOrder records.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('po_date', 'desc')
            ->columns([
                TextColumn::make('po_number')->label('No. PO')->badge()->searchable()->sortable(),
                TextColumn::make('contact.name')->label('Supplier')->searchable()->sortable(),
                TagFormHelper::makeTagsColumn(),
                TextColumn::make('po_date')->label('Tanggal PO')->date()->sortable(),
                TextColumn::make('expected_date')->label('Estimasi Tiba')->date()->placeholder('-')->toggleable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (PurchaseOrderStatus $state): string => $state->label())
                    ->color(static fn (PurchaseOrderStatus $state): string => $state->color()),
                TextColumn::make('grand_total')->label('Total PO')->money('IDR')->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->label('Status')->options(PurchaseOrderStatus::options()),
                TagFormHelper::makeTagFilter(),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make()->visible(static fn (PurchaseOrder $record): bool => static::canEdit($record)),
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
     * Build shared workflow actions for marking sent, converting to PurchaseBill, cancelling, and viewing the converted bill.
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
                ->url(static function (PurchaseOrder $record): string {
                    $companySlug = $record->company?->slug
                        ?? Company::query()->whereKey($record->company_id)->value('slug')
                        ?? Filament::getTenant()?->slug;

                    return route('transaction.print.purchase-order-pdf', [
                        'company' => $companySlug,
                        'purchaseOrderId' => $record->getKey(),
                    ]);
                }, shouldOpenInNewTab: true),
            Action::make('markAsSent')
                ->label('Tandai Terkirim')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('info')
                ->visible(static fn (PurchaseOrder $record): bool => $record->status === PurchaseOrderStatus::Draft)
                ->requiresConfirmation()
                ->action(function (PurchaseOrder $record, Action $action): void {
                    try {
                        app(PurchaseOrderService::class)->markAsSent($record);

                        Notification::make()
                            ->title("Pesanan Pembelian {$record->po_number} ditandai terkirim.")
                            ->success()
                            ->send();
                    } catch (DomainException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();
                        $action->halt();
                    }
                }),
            Action::make('convertToBill')
                ->label('Konversi ke Tagihan Pembelian')
                ->icon(Heroicon::OutlinedArrowRightCircle)
                ->color('primary')
                ->visible(static fn (PurchaseOrder $record): bool => $record->status->canConvert() && $record->converted_bill_id === null)
                ->modalHeading(static fn (PurchaseOrder $record): string => 'Konversi ke Tagihan Pembelian • '.$record->po_number)
                ->modalDescription('Menerbitkan Tagihan Pembelian baru, menambah stok barang (jika modul Inventori aktif), dan mencatat Jurnal Utang Usaha (jika modul Akuntansi aktif).')
                ->modalSubmitActionLabel('Terbitkan Tagihan Pembelian')
                ->schema([
                    DatePicker::make('bill_date')
                        ->label('Tanggal Tagihan')
                        ->required()
                        ->default(static fn () => now()->toDateString()),
                    DatePicker::make('due_date')
                        ->label('Tanggal Jatuh Tempo')
                        ->required()
                        ->default(static fn () => now()->addDays(14)->toDateString()),
                    TextInput::make('supplier_invoice_number')
                        ->label('No. Faktur Supplier (Opsional)')
                        ->nullable()
                        ->maxLength(100),
                ])
                ->action(function (PurchaseOrder $record, array $data, Action $action): void {
                    /** @var User|null $actor */
                    $actor = Auth::user();

                    try {
                        $bill = app(PurchaseOrderService::class)->convertToBill(
                            po: $record,
                            actor: $actor,
                            billDate: Carbon::parse((string) ($data['bill_date'] ?? now()->toDateString())),
                            dueDate: Carbon::parse((string) ($data['due_date'] ?? now()->addDays(14)->toDateString())),
                            supplierInvoiceNumber: filled($data['supplier_invoice_number'] ?? null)
                                ? trim((string) $data['supplier_invoice_number'])
                                : null,
                        );

                        Notification::make()
                            ->title("Tagihan Pembelian {$bill->bill_number} berhasil diterbitkan.")
                            ->success()
                            ->actions([
                                Action::make('viewBill')
                                    ->label('Buka Tagihan Pembelian')
                                    ->url(PurchaseBillResource::getUrl('view', ['record' => $bill->getKey()])),
                            ])
                            ->send();
                    } catch (DomainException|InvalidArgumentException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();
                        $action->halt();
                    }
                }),
            Action::make('viewConvertedBill')
                ->label('Lihat Tagihan')
                ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                ->color('success')
                ->visible(static fn (PurchaseOrder $record): bool => $record->status === PurchaseOrderStatus::Converted && $record->converted_bill_id !== null)
                ->url(static fn (PurchaseOrder $record): string => PurchaseBillResource::getUrl('view', ['record' => $record->converted_bill_id])),
            Action::make('cancelPo')
                ->label('Batalkan')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(static fn (PurchaseOrder $record): bool => $record->status->canConvert())
                ->requiresConfirmation()
                ->action(function (PurchaseOrder $record, Action $action): void {
                    try {
                        app(PurchaseOrderService::class)->cancelOrder($record);

                        Notification::make()->title("Pesanan Pembelian {$record->po_number} dibatalkan.")->warning()->send();
                    } catch (DomainException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();
                        $action->halt();
                    }
                }),
        ];
    }

    /**
     * Register Filament pages belonging to PurchaseOrderResource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListPurchaseOrders::route('/'),
            'create' => CreatePurchaseOrder::route('/create'),
            'view' => ViewPurchaseOrder::route('/{record}'),
            'edit' => EditPurchaseOrder::route('/{record}/edit'),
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

