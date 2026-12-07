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
use Filament\Forms\Components\Toggle;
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
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Support\TagFormHelper;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use Modules\Transaction\Enums\SalesQuoteStatus;
use Modules\Transaction\Filament\Resources\SalesQuoteResource\Pages\CreateSalesQuote;
use Modules\Transaction\Filament\Resources\SalesQuoteResource\Pages\EditSalesQuote;
use Modules\Transaction\Filament\Resources\SalesQuoteResource\Pages\ListSalesQuotes;
use Modules\Transaction\Filament\Resources\SalesQuoteResource\Pages\ViewSalesQuote;
use Modules\Transaction\Livewire\PublicOrderPaymentPage;
use Modules\Transaction\Models\SalesQuote;
use Modules\Transaction\Services\SalesQuoteService;
use Modules\Transaction\Support\OrderUiContext;
use UnitEnum;

/**
 * Tenant-scoped Kledo-style Sales Quotation resource with 1-click conversion into sales invoices.
 */
class SalesQuoteResource extends Resource
{
    use RequiresCompanyPermission;

    /**
     * Return the CompanyPermission required to manage sales quotations.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManageSalesAdvanced;
    }
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = SalesQuote::class;

    /**
     * Preserve a clean /sales-quotes slug inside the tenant panel.
     */
    protected static ?string $slug = 'sales-quotes';

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentDuplicate;

    /**
     * The sidebar navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Penawaran Penjualan';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Penjualan';

    /**
     * Sort order placing Sales Quotations directly above Sales Invoices inside Penjualan.
     */
    protected static ?int $navigationSort = 1;

    /**
     * Return the Indonesian plural model label.
     */
    public static function getPluralModelLabel(): string
    {
        return 'Penawaran Penjualan';
    }

    /**
     * Return the Indonesian singular model label.
     */
    public static function getModelLabel(): string
    {
        return 'Penawaran Penjualan';
    }

    /**
     * Eager load relations to avoid N+1 queries on table and detail views.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['company', 'branch', 'contact', 'tags', 'items', 'convertedOrder']);
    }

    /**
     * Prevent editing a quotation once it has already been converted into a sales invoice.
     */
    public static function canEdit(Model $record): bool
    {
        if (! $record instanceof SalesQuote || $record->status === SalesQuoteStatus::Converted) {
            return false;
        }

        return parent::canEdit($record);
    }

    /**
     * Prevent deleting converted quotations to maintain invoice traceability.
     */
    public static function canDelete(Model $record): bool
    {
        if (! $record instanceof SalesQuote || $record->status === SalesQuoteStatus::Converted) {
            return false;
        }

        return parent::canDelete($record);
    }

    /**
     * Define the native Filament 5 form schema for creating and editing sales quotations.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Penawaran Penjualan')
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
                            ->placeholder('Pilih pelanggan atau tambah baru')
                            ->options(static fn (): array => Contact::query()
                                ->customers()
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->createOptionModalHeading('Tambah Kontak Baru')
                            ->createOptionAction(static fn (Action $action): Action => $action
                                ->label('+ Tambah Kontak')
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

                                return (int) app(CreateQuickContactAction::class)->execute($tenant, $data)->getKey();
                            }),
                        DatePicker::make('quote_date')
                            ->label('Tanggal Penawaran')
                            ->required()
                            ->default(static fn () => now()->toDateString()),
                        DatePicker::make('valid_until')
                            ->label('Berlaku Hingga')
                            ->nullable()
                            ->default(static fn () => now()->addDays(14)->toDateString()),
                        TagFormHelper::makeTagSelect('tag_ids', 'Tag / Divisi')
                            ->columnSpanFull(),
                    ]),

                Section::make('Daftar Produk & Jasa')
                    ->schema([
                        Repeater::make('items')
                            ->label('Item Penawaran')
                            ->required()
                            ->minItems(1)
                            ->defaultItems(1)
                            ->columns(4)
                            ->live()
                            ->schema([
                                Select::make('product_variant_id')
                                    ->label('Produk / Jasa')
                                    ->required()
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
                                            $price = number_format((float) $variant->selling_price, 0, ',', '.');

                                            return [
                                                $variant->getKey() => "{$label} (Rp {$price} / {$variant->unit->value})",
                                            ];
                                        })
                                        ->all())
                                    ->afterStateUpdated(static function (?string $state, Set $set): void {
                                        if ($state === null || $state === '') {
                                            return;
                                        }

                                        $variant = ProductVariant::query()->find((int) $state);
                                        if ($variant instanceof ProductVariant) {
                                            $set('unit_price', bcadd((string) $variant->selling_price, '0', 2));
                                        }
                                    }),
                                TextInput::make('quantity')
                                    ->label('Jumlah')
                                    ->numeric()
                                    ->required()
                                    ->default('1.00')
                                    ->minValue(0.01)
                                    ->step('0.01')
                                    ->live(onBlur: true),
                                TextInput::make('unit_price')
                                    ->label('Harga Satuan (IDR)')
                                    ->numeric()
                                    ->required()
                                    ->default('0.00')
                                    ->minValue(0)
                                    ->step('0.01')
                                    ->live(onBlur: true),
                            ]),
                    ]),

                Section::make('Ringkasan Harga & Ketentuan')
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
                            ->label('Pajak (IDR)')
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
                            ->label('Catatan Penawaran')
                            ->rows(2)
                            ->nullable()
                            ->columnSpan(3),
                        Textarea::make('terms')
                            ->label('Syarat & Ketentuan')
                            ->rows(2)
                            ->nullable()
                            ->columnSpan(3),
                    ]),
            ]);
    }

    /**
     * Define the read-only detail infolist schema for viewing a SalesQuote.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Penawaran')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('quote_number')
                            ->label('Nomor Penawaran')
                            ->badge(),
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->formatStateUsing(static fn (SalesQuoteStatus $state): string => $state->label())
                            ->color(static fn (SalesQuoteStatus $state): string => $state->color()),
                        TextEntry::make('branch.name')
                            ->label('Cabang / Gudang'),
                        TextEntry::make('contact.name')
                            ->label('Pelanggan')
                            ->placeholder('-'),
                        TextEntry::make('quote_date')
                            ->label('Tanggal Penawaran')
                            ->date(),
                        TextEntry::make('valid_until')
                            ->label('Berlaku Hingga')
                            ->date()
                            ->placeholder('-'),
                        TextEntry::make('tags.name')
                            ->label('Tag / Divisi')
                            ->badge()
                            ->separator(',')
                            ->placeholder('-'),
                        TextEntry::make('convertedOrder.order_number')
                            ->label('Tagihan Hasil Konversi')
                            ->badge()
                            ->color('success')
                            ->placeholder('-'),
                        TextEntry::make('notes')
                            ->label('Catatan')
                            ->placeholder('-')
                            ->columnSpanFull(),
                        TextEntry::make('terms')
                            ->label('Syarat & Ketentuan')
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ]),
                Section::make('Daftar Item Penawaran')
                    ->schema([
                        RepeatableEntry::make('items')
                            ->label('')
                            ->columns(4)
                            ->schema([
                                TextEntry::make('item_name')->label('Produk / Jasa'),
                                TextEntry::make('quantity')
                                    ->label('Qty')
                                    ->formatStateUsing(static fn (string $state, mixed $record): string => rtrim(rtrim($state, '0'), '.').' '.($record->unit ?? '')),
                                TextEntry::make('unit_price')->label('Harga Satuan')->money('IDR'),
                                TextEntry::make('subtotal')->label('Subtotal')->money('IDR'),
                            ]),
                    ]),
                Section::make('Ringkasan Finansial')
                    ->columns(4)
                    ->schema([
                        TextEntry::make('subtotal')->label('Subtotal')->money('IDR'),
                        TextEntry::make('discount_amount')->label('Diskon')->money('IDR'),
                        TextEntry::make('tax_amount')->label('Pajak')->money('IDR'),
                        TextEntry::make('grand_total')->label('Total Penawaran')->money('IDR')->weight('bold'),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema and workflow actions for SalesQuote records.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('quote_date', 'desc')
            ->columns([
                TextColumn::make('quote_number')
                    ->label('No. Penawaran')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('contact.name')
                    ->label('Pelanggan')
                    ->placeholder('-')
                    ->searchable(),
                TagFormHelper::makeTagsColumn(),
                TextColumn::make('quote_date')
                    ->label('Tanggal')
                    ->date()
                    ->sortable(),
                TextColumn::make('valid_until')
                    ->label('Berlaku Hingga')
                    ->date()
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (SalesQuoteStatus $state): string => $state->label())
                    ->color(static fn (SalesQuoteStatus $state): string => $state->color()),
                TextColumn::make('grand_total')
                    ->label('Total Penawaran')
                    ->money('IDR')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(SalesQuoteStatus::options()),
                TagFormHelper::makeTagFilter(),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make()
                        ->visible(static fn (SalesQuote $record): bool => static::canEdit($record)),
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
     * Build shared workflow actions for sending, rejecting, viewing converted invoices, and 1-click conversion.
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
                ->url(static function (SalesQuote $record): string {
                    $companySlug = $record->company?->slug
                        ?? Company::query()->whereKey($record->company_id)->value('slug')
                        ?? Filament::getTenant()?->slug;

                    return route('transaction.print.sales-quote-pdf', [
                        'company' => $companySlug,
                        'salesQuoteId' => $record->getKey(),
                    ]);
                }, shouldOpenInNewTab: true),
            Action::make('markAsSent')
                ->label('Tandai Terkirim')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('info')
                ->visible(static fn (SalesQuote $record): bool => $record->status === SalesQuoteStatus::Draft)
                ->requiresConfirmation()
                ->action(function (SalesQuote $record, Action $action): void {
                    try {
                        app(SalesQuoteService::class)->markAsSent($record);

                        Notification::make()
                            ->title("Penawaran {$record->quote_number} ditandai terkirim.")
                            ->success()
                            ->send();
                    } catch (DomainException $exception) {
                        Notification::make()
                            ->title($exception->getMessage())
                            ->danger()
                            ->send();

                        $action->halt();
                    }
                }),
            Action::make('convertToOrder')
                ->label('Konversi ke Tagihan')
                ->icon(Heroicon::OutlinedArrowRightCircle)
                ->color('primary')
                ->visible(static fn (SalesQuote $record): bool => $record->status->canConvert() && $record->converted_order_id === null)
                ->modalHeading(static fn (SalesQuote $record): string => 'Konversi ke Tagihan • '.$record->quote_number)
                ->modalDescription('Tindakan ini akan menerbitkan Tagihan Penjualan baru beserta seluruh item dan Tag/Divisi dari penawaran ini.')
                ->modalSubmitActionLabel('Terbitkan Tagihan')
                ->schema([
                    DatePicker::make('due_date')
                        ->label('Tanggal Jatuh Tempo')
                        ->required()
                        ->default(static fn () => now()->addDays(7)->toDateString()),
                    Toggle::make('send_whatsapp')
                        ->label('Kirim Link /pay via WhatsApp')
                        ->default(false)
                        ->helperText('Kirim tautan pembayaran resmi ke nomor WhatsApp kontak (membutuhkan token Fonnte aktif).'),
                ])
                ->action(function (SalesQuote $record, array $data, Action $action): void {
                    /** @var User|null $actor */
                    $actor = Auth::user();
                    $dueDate = filled($data['due_date'] ?? null) ? Carbon::parse((string) $data['due_date']) : now()->addDays(7);
                    $sendWhatsapp = (bool) ($data['send_whatsapp'] ?? false);

                    try {
                        $order = app(SalesQuoteService::class)->convertToOrder(
                            quote: $record,
                            actor: $actor,
                            dueDate: $dueDate,
                            sendWhatsapp: $sendWhatsapp,
                        );

                        $tenantSlug = $record->company?->slug
                            ?? Company::query()->whereKey($record->company_id)->value('slug')
                            ?? Filament::getTenant()?->slug;

                        $payUrl = PublicOrderPaymentPage::getUrl([
                            'companySlug' => $tenantSlug,
                            'orderNumber' => $order->order_number,
                        ], panel: 'pay');

                        $orderUrl = OrderResource::getUrl('view', ['record' => $order->getKey()]);

                        Notification::make()
                            ->title("Tagihan {$order->order_number} berhasil diterbitkan.")
                            ->body("Link pembayaran publik: {$payUrl}")
                            ->success()
                            ->persistent()
                            ->actions([
                                Action::make('openOrder')
                                    ->label('Buka Tagihan')
                                    ->url($orderUrl),
                                Action::make('openPayLink')
                                    ->label('Buka Link /pay')
                                    ->url($payUrl, shouldOpenInNewTab: true),
                            ])
                            ->send();
                    } catch (DomainException|InvalidArgumentException $exception) {
                        Notification::make()
                            ->title($exception->getMessage())
                            ->danger()
                            ->send();

                        $action->halt();
                    }
                }),
            Action::make('viewConvertedOrder')
                ->label('Lihat Tagihan')
                ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                ->color('success')
                ->visible(static fn (SalesQuote $record): bool => $record->status === SalesQuoteStatus::Converted && $record->converted_order_id !== null)
                ->url(static fn (SalesQuote $record): string => OrderResource::getUrl('view', ['record' => $record->converted_order_id])),
            Action::make('markAsRejected')
                ->label('Tandai Ditolak')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(static fn (SalesQuote $record): bool => ! in_array($record->status, [SalesQuoteStatus::Converted, SalesQuoteStatus::Rejected], true))
                ->requiresConfirmation()
                ->action(function (SalesQuote $record, Action $action): void {
                    try {
                        app(SalesQuoteService::class)->markAsRejected($record);

                        Notification::make()
                            ->title("Penawaran {$record->quote_number} ditandai ditolak.")
                            ->warning()
                            ->send();
                    } catch (DomainException $exception) {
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
     * Register Filament pages belonging to SalesQuoteResource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListSalesQuotes::route('/'),
            'create' => CreateSalesQuote::route('/create'),
            'view' => ViewSalesQuote::route('/{record}'),
            'edit' => EditSalesQuote::route('/{record}/edit'),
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
        $sanitizedItems = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $qtyRaw = trim((string) ($item['quantity'] ?? '0'));
            $priceRaw = trim((string) ($item['unit_price'] ?? '0'));

            $sanitizedItems[] = [
                'quantity' => is_numeric($qtyRaw) && bccomp(bcadd($qtyRaw, '0', 4), '0.0000', 4) >= 0 ? $qtyRaw : '0',
                'unit_price' => is_numeric($priceRaw) && bccomp(bcadd($priceRaw, '0', 4), '0.0000', 4) >= 0 ? $priceRaw : '0',
            ];
        }

        $safeDiscount = is_numeric(trim($discount)) && bccomp(bcadd(trim($discount), '0', 4), '0.0000', 4) >= 0 ? trim($discount) : '0';
        $safeTax = is_numeric(trim($tax)) && bccomp(bcadd(trim($tax), '0', 4), '0.0000', 4) >= 0 ? trim($tax) : '0';

        return app(SalesQuoteService::class)->calculateTotals($sanitizedItems, $safeDiscount, $safeTax);
    }
}

