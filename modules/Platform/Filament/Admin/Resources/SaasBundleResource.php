<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources;

use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Modules\Platform\Filament\Admin\Resources\SaasBundleResource\Pages\CreateSaasBundle;
use Modules\Platform\Filament\Admin\Resources\SaasBundleResource\Pages\EditSaasBundle;
use Modules\Platform\Filament\Admin\Resources\SaasBundleResource\Pages\ListSaasBundles;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Services\SaasCatalogPricingService;
use UnitEnum;

/**
 * Super Admin Single-Source-of-Truth resource for SaaS subscription packages, strikethrough promos, modules, and centralized feature highlights.
 */
class SaasBundleResource extends Resource
{
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = SaasBundle::class;

    /**
     * Disable tenant scoping on the non-tenant Super Admin panel.
     */
    protected static bool $isScopedToTenant = false;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Katalog & Promo';

    /**
     * The Indonesian navigation label shown in /backoffice.
     */
    protected static ?string $navigationLabel = 'Paket Langganan';

    /**
     * The singular model label.
     */
    protected static ?string $modelLabel = 'Paket Langganan';

    /**
     * The plural model label.
     */
    protected static ?string $pluralModelLabel = 'Paket Langganan';

    /**
     * Sort order inside Katalog & Promo.
     */
    protected static ?int $navigationSort = 1;

    /**
     * Define the 2-tab create/edit form schema for SaasBundle records.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('Konfigurasi Paket Langganan')
                    ->columnSpanFull()
                    ->tabs([
                        Tab::make('Info & Harga/Promo')
                            ->icon(Heroicon::OutlinedCurrencyDollar)
                            ->schema([
                                Section::make('Identitas & Copy Bilingual (ID / EN)')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('name')
                                            ->label('Nama Paket (ID)')
                                            ->required()
                                            ->maxLength(255),
                                        TextInput::make('name_en')
                                            ->label('Nama Paket (EN)')
                                            ->nullable()
                                            ->maxLength(120),
                                        TextInput::make('slug')
                                            ->label('Slug Paket')
                                            ->required()
                                            ->alphaDash()
                                            ->unique(ignoreRecord: true)
                                            ->maxLength(100),
                                        TextInput::make('sort_order')
                                            ->label('Urutan Tampil')
                                            ->numeric()
                                            ->integer()
                                            ->minValue(0)
                                            ->default(0),
                                        Textarea::make('description_id')
                                            ->label('Deskripsi Singkat (ID)')
                                            ->rows(2)
                                            ->nullable(),
                                        Textarea::make('description_en')
                                            ->label('Deskripsi Singkat (EN)')
                                            ->rows(2)
                                            ->nullable(),
                                    ]),

                                Section::make('Harga Normal & Harga Promo (Harga Coret)')
                                    ->description('Semua nominal disimpan presisi DECIMAL(19,4). Harga coret otomatis tampil saat harga promo < harga normal dalam periode promo.')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('monthly_price')
                                            ->label('Harga Bulanan Normal')
                                            ->required()
                                            ->numeric()
                                            ->minValue(0)
                                            ->default('0.0000')
                                            ->prefix('Rp'),
                                        TextInput::make('yearly_price')
                                            ->label('Harga Tahunan Normal (12 Bln)')
                                            ->required()
                                            ->numeric()
                                            ->minValue(0)
                                            ->default('0.0000')
                                            ->prefix('Rp'),
                                        TextInput::make('promo_monthly_price')
                                            ->label('Harga Promo Bulanan (Opsional)')
                                            ->numeric()
                                            ->minValue(0)
                                            ->nullable()
                                            ->prefix('Rp')
                                            ->helperText('Harus lebih kecil dari harga bulanan normal agar tampil sebagai harga coret.'),
                                        TextInput::make('promo_yearly_price')
                                            ->label('Harga Promo Tahunan (Opsional)')
                                            ->numeric()
                                            ->minValue(0)
                                            ->nullable()
                                            ->prefix('Rp'),
                                        TextInput::make('promo_badge_id')
                                            ->label('Label Badge Promo (ID)')
                                            ->placeholder('Contoh: Promo Peluncuran')
                                            ->maxLength(80)
                                            ->nullable(),
                                        TextInput::make('promo_badge_en')
                                            ->label('Label Badge Promo (EN)')
                                            ->placeholder('Contoh: Launch Promo')
                                            ->maxLength(80)
                                            ->nullable(),
                                        DateTimePicker::make('promo_starts_at')
                                            ->label('Promo Mulai Berlaku')
                                            ->native(false)
                                            ->seconds(false)
                                            ->nullable(),
                                        DateTimePicker::make('promo_ends_at')
                                            ->label('Promo Berakhir')
                                            ->native(false)
                                            ->seconds(false)
                                            ->nullable(),
                                    ]),

                                Section::make('Badge Sorotan & Visibilitas')
                                    ->columns(3)
                                    ->schema([
                                        Toggle::make('is_popular')
                                            ->label('Tandai Paling Populer')
                                            ->default(false),
                                        Toggle::make('is_active')
                                            ->label('Paket Aktif')
                                            ->default(true),
                                        Toggle::make('show_on_landing')
                                            ->label('Tampilkan di Website Publik')
                                            ->default(true),
                                        TextInput::make('badge_label_id')
                                            ->label('Label Badge Paket (ID)')
                                            ->placeholder('Contoh: Paling Populer')
                                            ->maxLength(60)
                                            ->nullable(),
                                        TextInput::make('badge_label_en')
                                            ->label('Label Badge Paket (EN)')
                                            ->placeholder('Contoh: Most Popular')
                                            ->maxLength(60)
                                            ->nullable(),
                                    ]),
                            ]),

                        Tab::make('Daftar Fitur & Modul')
                            ->icon(Heroicon::OutlinedCheckBadge)
                            ->schema([
                                Section::make('Modul SaaS yang Termasuk')
                                    ->description('Centang modul berbayar yang otomatis aktif ketika tenant berlangganan paket ini.')
                                    ->schema([
                                        CheckboxList::make('module_ids')
                                            ->label('Modul Termasuk')
                                            ->options(static fn (): array => SaasModule::query()
                                                ->orderBy('sort_order')
                                                ->orderBy('name')
                                                ->pluck('name', 'id')
                                                ->all())
                                            ->columns(3),
                                    ]),

                                Section::make('Daftar Fitur Paket (Single Source of Truth)')
                                    ->description('Daftar checklist fitur ini otomatis tampil seragam di Landing Page (/), Halaman Harga (/harga), dan Panel Billing Tenant (/app).')
                                    ->schema([
                                        Repeater::make('feature_highlights')
                                            ->label('Daftar Fitur Paket')
                                            ->schema([
                                                TextInput::make('label_id')
                                                    ->label('Fitur (Bahasa Indonesia)')
                                                    ->required()
                                                    ->maxLength(200),
                                                TextInput::make('label_en')
                                                    ->label('Feature (English)')
                                                    ->nullable()
                                                    ->maxLength(200),
                                                Toggle::make('included')
                                                    ->label('Termasuk')
                                                    ->default(true)
                                                    ->inline(false),
                                            ])
                                            ->columns(3)
                                            ->reorderable()
                                            ->collapsible()
                                            ->defaultItems(0)
                                            ->addActionLabel('Tambah Item Fitur'),
                                    ]),
                            ]),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema for SaasBundle records.
     */
    public static function table(Table $table): Table
    {
        $pricingService = app(SaasCatalogPricingService::class);

        return $table
            ->defaultSort('sort_order', 'asc')
            ->columns([
                TextColumn::make('sort_order')
                    ->label('#')
                    ->sortable(),
                TextColumn::make('name')
                    ->label('Paket')
                    ->description(static fn (SaasBundle $record): string => $record->slug)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('monthly_price')
                    ->label('Bulanan')
                    ->extraCellAttributes(['class' => 'tabular-nums'])
                    ->state(static function (SaasBundle $record) use ($pricingService): string {
                        $resolved = $pricingService->resolveBundlePricing($record, 'id');

                        if ($resolved['has_active_monthly_promo']) {
                            return "{$resolved['monthly_effective_formatted']} (Promo dari {$resolved['monthly_normal_formatted']})";
                        }

                        return (string) $resolved['monthly_effective_formatted'];
                    })
                    ->sortable(),
                TextColumn::make('yearly_price')
                    ->label('Tahunan')
                    ->extraCellAttributes(['class' => 'tabular-nums'])
                    ->state(static function (SaasBundle $record) use ($pricingService): string {
                        $resolved = $pricingService->resolveBundlePricing($record, 'id');

                        if ($resolved['has_active_yearly_promo']) {
                            return "{$resolved['yearly_effective_formatted']} (Promo dari {$resolved['yearly_normal_formatted']})";
                        }

                        return (string) $resolved['yearly_effective_formatted'];
                    })
                    ->sortable(),
                TextColumn::make('modules_count')
                    ->label('Modul')
                    ->badge()
                    ->color('info')
                    ->state(static fn (SaasBundle $record): string => count(is_array($record->module_ids) ? $record->module_ids : []).' modul'),
                TextColumn::make('features_count')
                    ->label('Fitur')
                    ->badge()
                    ->color('gray')
                    ->state(static fn (SaasBundle $record): string => count(is_array($record->feature_highlights) ? $record->feature_highlights : []).' fitur'),
                IconColumn::make('is_popular')
                    ->label('Populer')
                    ->boolean(),
                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean()
                    ->sortable(),
                IconColumn::make('show_on_landing')
                    ->label('Landing')
                    ->boolean(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Status Aktif'),
                TernaryFilter::make('show_on_landing')
                    ->label('Tampil di Landing'),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * Register pages belonging to the SaasBundle resource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListSaasBundles::route('/'),
            'create' => CreateSaasBundle::route('/create'),
            'edit' => EditSaasBundle::route('/{record}/edit'),
        ];
    }
}
