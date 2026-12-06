<?php

declare(strict_types=1);

namespace Modules\Core\Filament\Resources;

use App\Concerns\RequiresModule;
use App\Models\Company;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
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
use Modules\Core\Enums\StockAdjustmentReason;
use Modules\Core\Filament\Resources\StockAdjustmentResource\Pages\CreateStockAdjustment;
use Modules\Core\Filament\Resources\StockAdjustmentResource\Pages\ListStockAdjustments;
use Modules\Core\Filament\Resources\StockAdjustmentResource\Pages\ViewStockAdjustment;
use Modules\Core\Models\Branch;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\StockAdjustment;
use Modules\Core\Support\TagFormHelper;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use UnitEnum;

/**
 * Tenant-scoped Stock Opname / Inventory Adjustment resource gated by inventory module and ManageInventory permission.
 */
class StockAdjustmentResource extends Resource
{
    use RequiresCompanyPermission;
    use RequiresModule;

    /**
     * Return the required module slug controlling access to stock adjustments.
     */
    public static function requiredModuleSlug(): string
    {
        return 'inventory';
    }

    /**
     * Return the CompanyPermission required to view and record stock opname adjustments.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManageInventory;
    }

    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = StockAdjustment::class;

    /**
     * Explicit route slug inside the tenant panel.
     */
    protected static ?string $slug = 'stock-adjustments';

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Penyesuaian Stok';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Produk & Inventori';

    /**
     * Sort order placing Penyesuaian Stok directly beneath Stok & Inventori.
     */
    protected static ?int $navigationSort = 4;

    /**
     * Return the Indonesian plural model label.
     */
    public static function getPluralModelLabel(): string
    {
        return 'Penyesuaian Stok';
    }

    /**
     * Return the Indonesian singular model label.
     */
    public static function getModelLabel(): string
    {
        return 'Penyesuaian Stok';
    }

    /**
     * Eager load relations for table and detail views without N+1 queries.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['branch', 'tags', 'creator', 'journal', 'items.variant.product']);
    }

    /**
     * Prevent editing posted stock adjustments to preserve inventory and journal audit trails.
     */
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /**
     * Prevent deleting posted stock adjustments to preserve stock movement history.
     */
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * Define the native Filament 5 form schema for recording Stock Opname / Adjustments.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Penyesuaian Stok')
                    ->columns(2)
                    ->schema([
                        Select::make('branch_id')
                            ->label('Cabang / Gudang')
                            ->required()
                            ->searchable()
                            ->preload()
                            ->live()
                            ->default(static fn (): ?int => Branch::query()
                                ->orderByDesc('is_main')
                                ->orderBy('id')
                                ->value('id'))
                            ->options(static fn (): array => Branch::query()
                                ->orderByDesc('is_main')
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all()),
                        DatePicker::make('adjustment_date')
                            ->label('Tanggal Opname')
                            ->required()
                            ->default(static fn () => now()->toDateString()),
                        Select::make('reason')
                            ->label('Alasan Penyesuaian')
                            ->required()
                            ->default(StockAdjustmentReason::Opname->value)
                            ->options(StockAdjustmentReason::options()),
                        TagFormHelper::makeTagSelect('tag_ids', 'Tag / Divisi (Opsional)'),
                        Textarea::make('notes')
                            ->label('Catatan Opname / Keterangan')
                            ->rows(2)
                            ->nullable()
                            ->columnSpanFull(),
                    ]),

                Section::make('Daftar Produk Opname')
                    ->description('Pilih produk berstok untuk menampilkan Stok Sistem saat ini, lalu masukkan hasil hitung fisik.')
                    ->schema([
                        Repeater::make('items')
                            ->label('Item Produk')
                            ->required()
                            ->minItems(1)
                            ->defaultItems(1)
                            ->columns(5)
                            ->live()
                            ->schema([
                                Select::make('product_variant_id')
                                    ->label('Produk / Varian')
                                    ->required()
                                    ->searchable()
                                    ->live()
                                    ->columnSpan(2)
                                    ->options(static fn (): array => ProductVariant::query()
                                        ->with('product')
                                        ->where('is_active', true)
                                        ->whereHas('product', static fn (Builder $query): Builder => $query->where('track_stock', true))
                                        ->orderBy('id')
                                        ->get()
                                        ->mapWithKeys(static function (ProductVariant $variant): array {
                                            $productName = trim((string) ($variant->product?->name ?? ''));
                                            $variantName = trim((string) $variant->name);
                                            $label = $productName !== '' && $variantName !== ''
                                                ? "{$productName} - {$variantName}"
                                                : ($productName !== '' ? $productName : $variantName);

                                            return [$variant->getKey() => "{$variant->sku} • {$label} ({$variant->unit->value})"];
                                        })
                                        ->all())
                                    ->afterStateUpdated(static function (?string $state, Get $get, Set $set): void {
                                        $branchId = (int) ($get('../../branch_id') ?? 0);
                                        $variantId = (int) ($state ?? 0);
                                        $sysQty = static::resolveBranchSystemStock($branchId, $variantId);
                                        $set('system_quantity_preview', $sysQty);
                                        if ($get('counted_quantity') === null || $get('counted_quantity') === '') {
                                            $set('counted_quantity', $sysQty);
                                        }
                                    }),
                                TextInput::make('system_quantity_preview')
                                    ->label('Stok Sistem')
                                    ->disabled()
                                    ->dehydrated(false)
                                    ->default('0.00')
                                    ->extraInputAttributes(['class' => 'tabular-nums']),
                                TextInput::make('counted_quantity')
                                    ->label('Stok Fisik / Aktual')
                                    ->numeric()
                                    ->required()
                                    ->minValue(0)
                                    ->step('0.01')
                                    ->live(onBlur: true)
                                    ->extraInputAttributes(['class' => 'tabular-nums']),
                                Placeholder::make('delta_preview')
                                    ->label('Selisih')
                                    ->content(static function (Get $get): string {
                                        $branchId = (int) ($get('../../branch_id') ?? 0);
                                        $variantId = (int) ($get('product_variant_id') ?? 0);
                                        $sysQty = static::resolveBranchSystemStock($branchId, $variantId);
                                        $countedRaw = trim((string) ($get('counted_quantity') ?? ''));

                                        if ($variantId <= 0 || $countedRaw === '' || ! is_numeric($countedRaw)) {
                                            return '-';
                                        }

                                        $delta = bcsub(bcadd($countedRaw, '0', 2), $sysQty, 2);
                                        $prefix = bccomp($delta, '0.00', 2) > 0 ? '+' : '';

                                        return $prefix.$delta;
                                    }),
                            ]),
                    ]),
            ]);
    }

    /**
     * Define the read-only detail infolist schema for a recorded StockAdjustment.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Detail Penyesuaian Stok')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('adjustment_number')->label('No. Penyesuaian')->badge(),
                        TextEntry::make('adjustment_date')->label('Tanggal')->date(),
                        TextEntry::make('reason')
                            ->label('Alasan')
                            ->badge()
                            ->formatStateUsing(static fn (StockAdjustmentReason $state): string => $state->label())
                            ->color(static fn (StockAdjustmentReason $state): string => $state->color()),
                        TextEntry::make('branch.name')->label('Cabang / Gudang'),
                        TextEntry::make('total_value_impact')
                            ->label('Dampak Nilai Persediaan')
                            ->money('IDR')
                            ->weight('bold'),
                        TextEntry::make('journal.journal_number')
                            ->label('Jurnal Akuntansi')
                            ->badge()
                            ->color('success')
                            ->placeholder('Tanpa Jurnal'),
                        TextEntry::make('tags.name')
                            ->label('Tag / Divisi')
                            ->badge()
                            ->separator(',')
                            ->placeholder('-'),
                        TextEntry::make('creator.name')->label('Dicatat Oleh')->placeholder('-'),
                        TextEntry::make('notes')->label('Catatan')->placeholder('-')->columnSpanFull(),
                    ]),
                Section::make('Rincian Item Opname')
                    ->schema([
                        RepeatableEntry::make('items')
                            ->label('')
                            ->columns(6)
                            ->schema([
                                TextEntry::make('variant.sku')->label('SKU')->badge(),
                                TextEntry::make('variant.product.name')->label('Produk'),
                                TextEntry::make('system_quantity')->label('Stok Sistem')->numeric(2),
                                TextEntry::make('counted_quantity')->label('Stok Fisik')->numeric(2),
                                TextEntry::make('quantity_delta')->label('Selisih')->numeric(2),
                                TextEntry::make('value_impact')->label('Dampak Nilai')->money('IDR'),
                            ]),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema for StockAdjustment records.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('adjustment_date', 'desc')
            ->columns([
                TextColumn::make('adjustment_number')
                    ->label('No. Penyesuaian')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('adjustment_date')
                    ->label('Tanggal')
                    ->date()
                    ->sortable(),
                TextColumn::make('branch.name')
                    ->label('Cabang / Gudang')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('reason')
                    ->label('Alasan')
                    ->badge()
                    ->formatStateUsing(static fn (StockAdjustmentReason $state): string => $state->label())
                    ->color(static fn (StockAdjustmentReason $state): string => $state->color()),
                TagFormHelper::makeTagsColumn(),
                TextColumn::make('total_value_impact')
                    ->label('Dampak Nilai')
                    ->money('IDR')
                    ->extraAttributes(['class' => 'tabular-nums font-semibold'])
                    ->sortable(),
                TextColumn::make('journal.journal_number')
                    ->label('No. Jurnal')
                    ->badge()
                    ->color('gray')
                    ->placeholder('-'),
            ])
            ->filters([
                SelectFilter::make('reason')
                    ->label('Alasan')
                    ->options(StockAdjustmentReason::options()),
                SelectFilter::make('branch_id')
                    ->label('Cabang / Gudang')
                    ->relationship('branch', 'name'),
                TagFormHelper::makeTagFilter(),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * Register Filament pages belonging to StockAdjustmentResource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListStockAdjustments::route('/'),
            'create' => CreateStockAdjustment::route('/create'),
            'view' => ViewStockAdjustment::route('/{record}'),
        ];
    }

    /**
     * Resolve current system stock quantity for the selected branch and product variant safely.
     */
    private static function resolveBranchSystemStock(int $branchId, int $variantId): string
    {
        if ($branchId <= 0 || $variantId <= 0) {
            return '0.00';
        }

        $qty = InventoryStock::query()
            ->where('branch_id', $branchId)
            ->where('product_variant_id', $variantId)
            ->value('quantity');

        return $qty !== null ? bcadd((string) $qty, '0', 2) : '0.00';
    }
}

