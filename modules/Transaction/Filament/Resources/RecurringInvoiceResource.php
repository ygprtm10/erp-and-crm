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
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Modules\Core\Actions\CreateQuickContactAction;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Support\TagFormHelper;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use Modules\Transaction\Enums\RecurringFrequency;
use Modules\Transaction\Enums\RecurringInvoiceStatus;
use Modules\Transaction\Filament\Resources\RecurringInvoiceResource\Pages\CreateRecurringInvoice;
use Modules\Transaction\Filament\Resources\RecurringInvoiceResource\Pages\EditRecurringInvoice;
use Modules\Transaction\Filament\Resources\RecurringInvoiceResource\Pages\ListRecurringInvoices;
use Modules\Transaction\Filament\Resources\RecurringInvoiceResource\Pages\ViewRecurringInvoice;
use Modules\Transaction\Filament\Resources\RecurringInvoiceResource\RelationManagers\GeneratedOrdersRelationManager;
use Modules\Transaction\Livewire\PublicOrderPaymentPage;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\RecurringInvoice;
use Modules\Transaction\Services\RecurringInvoiceService;
use Modules\Transaction\Support\OrderUiContext;
use UnitEnum;

/**
 * Tenant-scoped generic Recurring Invoice schedule resource with Dry Run simulation, manual generation, and order history.
 */
class RecurringInvoiceResource extends Resource
{
    use RequiresCompanyPermission;

    /**
     * Return the CompanyPermission required to manage recurring invoice schedules.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManageSalesAdvanced;
    }
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = RecurringInvoice::class;

    /**
     * Preserve a clean /recurring-invoices route slug inside the tenant panel.
     */
    protected static ?string $slug = 'recurring-invoices';

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPathRoundedSquare;

    /**
     * The sidebar navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Transaksi Berulang';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Penjualan';

    /**
     * Sort order placing Recurring Invoices directly below Sales Invoices inside Penjualan.
     */
    protected static ?int $navigationSort = 3;

    /**
     * Return the Indonesian plural model label.
     */
    public static function getPluralModelLabel(): string
    {
        return 'Transaksi Berulang';
    }

    /**
     * Return the Indonesian singular model label.
     */
    public static function getModelLabel(): string
    {
        return 'Transaksi Berulang';
    }

    /**
     * Eager load schedule relations to prevent N+1 queries on table and detail views.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['company', 'branch', 'contact', 'tags', 'items']);
    }

    /**
     * Define the native Filament 5 form schema for creating and editing recurring invoice schedules.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Jadwal Penagihan')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Nama Jadwal')
                            ->required()
                            ->maxLength(160)
                            ->placeholder('Contoh: Sewa Kamar A-01 - Ahmad Fauzi')
                            ->columnSpanFull(),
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
                            ->placeholder('Pilih kontak pelanggan')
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
                        TagFormHelper::makeTagSelect('tag_ids', 'Tag / Divisi')
                            ->columnSpanFull(),
                    ]),

                Section::make('Pengaturan Siklus & Otomatisasi')
                    ->columns(3)
                    ->schema([
                        Select::make('frequency')
                            ->label('Frekuensi')
                            ->required()
                            ->live()
                            ->default(RecurringFrequency::Monthly->value)
                            ->options(RecurringFrequency::options()),
                        TextInput::make('interval_count')
                            ->label('Setiap (Interval)')
                            ->numeric()
                            ->integer()
                            ->required()
                            ->default(1)
                            ->minValue(1)
                            ->maxValue(365),
                        TextInput::make('day_of_month')
                            ->label('Tanggal Penagihan Bulanan (1–31)')
                            ->numeric()
                            ->integer()
                            ->nullable()
                            ->minValue(1)
                            ->maxValue(31)
                            ->visible(static fn (Get $get): bool => ($get('frequency') instanceof RecurringFrequency
                                ? $get('frequency')->value
                                : (string) $get('frequency')) === RecurringFrequency::Monthly->value)
                            ->helperText('Jika diset 31, bulan Februari otomatis menyesuaikan ke tanggal 28/29 lalu kembali ke 31 pada Maret.'),
                        DatePicker::make('next_run_date')
                            ->label('Tanggal Terbit Berikutnya')
                            ->required()
                            ->default(static fn () => now()->toDateString()),
                        TextInput::make('due_days')
                            ->label('Jatuh Tempo (Hari)')
                            ->numeric()
                            ->integer()
                            ->required()
                            ->default(7)
                            ->minValue(0)
                            ->maxValue(365)
                            ->suffix('hari'),
                        DatePicker::make('end_date')
                            ->label('Tanggal Berakhir (Opsional)')
                            ->nullable(),
                        Toggle::make('auto_send_whatsapp')
                            ->label('Kirim Link /pay via WhatsApp Otomatis')
                            ->default(true)
                            ->inline(false)
                            ->columnSpan(2),
                        Select::make('status')
                            ->label('Status Jadwal')
                            ->required()
                            ->default(RecurringInvoiceStatus::Active->value)
                            ->options(RecurringInvoiceStatus::options()),
                        Textarea::make('notes')
                            ->label('Catatan Tagihan')
                            ->rows(2)
                            ->nullable()
                            ->columnSpanFull(),
                    ]),

                Section::make('Daftar Item Tagihan Berulang')
                    ->schema([
                        Repeater::make('items')
                            ->label('Item Produk & Jasa')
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
                        Placeholder::make('estimated_subtotal')
                            ->label('Estimasi Total per Siklus')
                            ->content(static fn (Get $get): string => OrderUiContext::formatRupiah(
                                static::computeItemsSubtotal((array) ($get('items') ?? [])),
                            )),
                    ]),
            ]);
    }

    /**
     * Define the read-only detail infolist schema for viewing a recurring schedule.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Detail Jadwal Transaksi Berulang')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('name')->label('Nama Jadwal')->weight('bold'),
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->formatStateUsing(static fn (RecurringInvoiceStatus $state): string => $state->label())
                            ->color(static fn (RecurringInvoiceStatus $state): string => $state->color()),
                        TextEntry::make('frequency')
                            ->label('Siklus')
                            ->badge()
                            ->formatStateUsing(static fn (RecurringFrequency $state, RecurringInvoice $record): string => 'Setiap '.$record->interval_count.' '.$state->label()),
                        TextEntry::make('contact.name')->label('Pelanggan')->placeholder('-'),
                        TextEntry::make('branch.name')->label('Cabang / Gudang'),
                        TextEntry::make('tags.name')->label('Tag / Divisi')->badge()->separator(',')->placeholder('-'),
                        TextEntry::make('next_run_date')->label('Terbit Berikutnya')->date(),
                        TextEntry::make('due_days')->label('Jatuh Tempo')->formatStateUsing(static fn (int $state): string => "{$state} hari"),
                        TextEntry::make('last_run_at')->label('Terakhir Terbit')->dateTime()->placeholder('Belum pernah'),
                        TextEntry::make('end_date')->label('Tanggal Berakhir')->date()->placeholder('Tanpa batas'),
                        IconEntry::make('auto_send_whatsapp')->label('Kirim WA Otomatis')->boolean(),
                        TextEntry::make('estimated_total')
                            ->label('Estimasi per Siklus')
                            ->state(static fn (RecurringInvoice $record): string => OrderUiContext::formatRupiah($record->calculateEstimatedSubtotal()))
                            ->weight('bold'),
                        TextEntry::make('notes')->label('Catatan')->placeholder('-')->columnSpanFull(),
                    ]),
                Section::make('Item Template')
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
                                TextEntry::make('line_subtotal')
                                    ->label('Subtotal')
                                    ->state(static fn (mixed $record): string => bcmul((string) $record->quantity, (string) $record->unit_price, 4))
                                    ->money('IDR'),
                            ]),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema and row workflow actions for RecurringInvoice records.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('next_run_date', 'asc')
            ->columns([
                TextColumn::make('name')
                    ->label('Nama Jadwal')
                    ->searchable()
                    ->sortable()
                    ->weight('medium'),
                TextColumn::make('contact.name')
                    ->label('Pelanggan')
                    ->placeholder('-')
                    ->searchable(),
                TagFormHelper::makeTagsColumn(),
                TextColumn::make('frequency')
                    ->label('Siklus')
                    ->badge()
                    ->color('info')
                    ->formatStateUsing(static fn (RecurringFrequency $state, RecurringInvoice $record): string => $record->interval_count > 1
                        ? "{$record->interval_count}× {$state->label()}"
                        : $state->label()),
                TextColumn::make('next_run_date')
                    ->label('Terbit Berikutnya')
                    ->date()
                    ->sortable(),
                TextColumn::make('estimated_total')
                    ->label('Estimasi Tagihan')
                    ->state(static fn (RecurringInvoice $record): string => $record->calculateEstimatedSubtotal())
                    ->money('IDR'),
                IconColumn::make('auto_send_whatsapp')
                    ->label('Auto WA')
                    ->boolean()
                    ->toggleable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (RecurringInvoiceStatus $state): string => $state->label())
                    ->color(static fn (RecurringInvoiceStatus $state): string => $state->color()),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(RecurringInvoiceStatus::options()),
                SelectFilter::make('frequency')
                    ->label('Frekuensi')
                    ->options(RecurringFrequency::options()),
                TagFormHelper::makeTagFilter(),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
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
     * Build shared row and header workflow actions for generating now and pausing/activating schedules.
     *
     * @return array<int, Action>
     */
    public static function getWorkflowActions(): array
    {
        return [
            Action::make('generateNow')
                ->label('Terbitkan Sekarang')
                ->icon(Heroicon::OutlinedBolt)
                ->color('primary')
                ->visible(static fn (RecurringInvoice $record): bool => $record->status === RecurringInvoiceStatus::Active)
                ->requiresConfirmation()
                ->modalHeading(static fn (RecurringInvoice $record): string => 'Terbitkan Tagihan Sekarang • '.$record->name)
                ->modalDescription('Tagihan Penjualan akan diterbitkan untuk siklus tanggal terbit berikutnya dan jadwal akan otomatis maju ke siklus selanjutnya.')
                ->schema([
                    Toggle::make('send_whatsapp')
                        ->label('Kirim Link /pay via WhatsApp')
                        ->default(static fn (RecurringInvoice $record): bool => (bool) $record->auto_send_whatsapp),
                ])
                ->action(function (RecurringInvoice $record, array $data, Action $action): void {
                    /** @var User|null $actor */
                    $actor = Auth::user();

                    try {
                        $order = app(RecurringInvoiceService::class)->generateInvoiceForSchedule(
                            schedule: $record,
                            actor: $actor,
                            overrideSendWhatsapp: (bool) ($data['send_whatsapp'] ?? false),
                        );

                        if (! $order instanceof Order) {
                            Notification::make()
                                ->title('Tagihan untuk periode ini sudah pernah diterbitkan atau jadwal tidak aktif.')
                                ->warning()
                                ->send();

                            return;
                        }

                        $companySlug = $record->company?->slug
                            ?? Company::query()->whereKey($record->company_id)->value('slug')
                            ?? Filament::getTenant()?->slug;

                        $payUrl = PublicOrderPaymentPage::getUrl([
                            'companySlug' => $companySlug,
                            'orderNumber' => $order->order_number,
                        ], panel: 'pay');

                        Notification::make()
                            ->title("Tagihan {$order->order_number} berhasil diterbitkan.")
                            ->body("Link pembayaran publik: {$payUrl}")
                            ->success()
                            ->actions([
                                Action::make('viewOrder')
                                    ->label('Lihat Tagihan')
                                    ->url(OrderResource::getUrl('view', ['record' => $order->getKey()])),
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
            Action::make('pauseSchedule')
                ->label('Jeda')
                ->icon(Heroicon::OutlinedPauseCircle)
                ->color('warning')
                ->visible(static fn (RecurringInvoice $record): bool => $record->status === RecurringInvoiceStatus::Active)
                ->requiresConfirmation()
                ->action(function (RecurringInvoice $record): void {
                    $record->update(['status' => RecurringInvoiceStatus::Paused]);

                    Notification::make()
                        ->title("Jadwal {$record->name} dijeda.")
                        ->warning()
                        ->send();
                }),
            Action::make('activateSchedule')
                ->label('Aktifkan')
                ->icon(Heroicon::OutlinedPlayCircle)
                ->color('success')
                ->visible(static fn (RecurringInvoice $record): bool => $record->status === RecurringInvoiceStatus::Paused)
                ->requiresConfirmation()
                ->action(function (RecurringInvoice $record): void {
                    $record->update(['status' => RecurringInvoiceStatus::Active]);

                    Notification::make()
                        ->title("Jadwal {$record->name} diaktifkan kembali.")
                        ->success()
                        ->send();
                }),
        ];
    }

    /**
     * Register the generated sales orders relation manager on View and Edit pages.
     *
     * @return array<int, class-string>
     */
    public static function getRelations(): array
    {
        return [
            GeneratedOrdersRelationManager::class,
        ];
    }

    /**
     * Register Filament pages belonging to RecurringInvoiceResource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListRecurringInvoices::route('/'),
            'create' => CreateRecurringInvoice::route('/create'),
            'view' => ViewRecurringInvoice::route('/{record}'),
            'edit' => EditRecurringInvoice::route('/{record}/edit'),
        ];
    }

    /**
     * Compute live preview subtotal across schedule repeater items using bcmath.
     *
     * @param  array<int|string, mixed>  $items
     */
    private static function computeItemsSubtotal(array $items): string
    {
        $total = '0.0000';

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $qtyRaw = trim((string) ($item['quantity'] ?? '0'));
            $priceRaw = trim((string) ($item['unit_price'] ?? '0'));

            if (! is_numeric($qtyRaw) || ! is_numeric($priceRaw)) {
                continue;
            }

            $qty = bcadd($qtyRaw, '0', 4);
            $price = bcadd($priceRaw, '0', 4);

            if (bccomp($qty, '0.0000', 4) > 0 && bccomp($price, '0.0000', 4) >= 0) {
                $total = bcadd($total, bcmul($qty, $price, 4), 4);
            }
        }

        return $total;
    }
}

