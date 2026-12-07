<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources;

use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Modules\Platform\Filament\Admin\Resources\SaasModuleResource\Pages\CreateSaasModule;
use Modules\Platform\Filament\Admin\Resources\SaasModuleResource\Pages\EditSaasModule;
use Modules\Platform\Filament\Admin\Resources\SaasModuleResource\Pages\ListSaasModules;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Services\SaasCatalogPricingService;
use UnitEnum;

/**
 * Super Admin resource for managing global SaaS add-on modules, bilingual copy, and normal/promo pricing.
 */
class SaasModuleResource extends Resource
{
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = SaasModule::class;

    /**
     * Disable tenant scoping on the non-tenant Super Admin panel.
     */
    protected static bool $isScopedToTenant = false;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Katalog & Promo';

    /**
     * The Indonesian navigation label shown in /backoffice.
     */
    protected static ?string $navigationLabel = 'Modul Add-On';

    /**
     * The singular model label.
     */
    protected static ?string $modelLabel = 'Modul Add-On';

    /**
     * The plural model label.
     */
    protected static ?string $pluralModelLabel = 'Modul Add-On';

    /**
     * Sort order inside Katalog & Promo.
     */
    protected static ?int $navigationSort = 2;

    /**
     * Define the bilingual create/edit form schema for SaasModule records.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Identitas & Deskripsi Modul (ID / EN)')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Nama Modul (ID)')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('name_en')
                            ->label('Nama Modul (EN)')
                            ->nullable()
                            ->maxLength(120),
                        TextInput::make('slug')
                            ->label('Slug Modul')
                            ->required()
                            ->alphaDash()
                            ->unique(ignoreRecord: true)
                            ->maxLength(100),
                        Select::make('required_modules')
                            ->label('Modul Prasyarat (Opsional)')
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->options(static fn (?SaasModule $record): array => SaasModule::query()
                                ->when($record !== null, static fn ($query) => $query->whereKeyNot($record->getKey()))
                                ->pluck('name', 'slug')
                                ->all()),
                        Textarea::make('description_id')
                            ->label('Deskripsi (ID)')
                            ->rows(2)
                            ->nullable(),
                        Textarea::make('description_en')
                            ->label('Deskripsi (EN)')
                            ->rows(2)
                            ->nullable(),
                    ]),

                Section::make('Harga Normal & Promo Add-On')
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
                            ->label('Harga Tahunan Normal (Opsional)')
                            ->numeric()
                            ->minValue(0)
                            ->nullable()
                            ->prefix('Rp')
                            ->helperText('Kosongkan untuk menghitung otomatis 12 x harga bulanan.'),
                        TextInput::make('promo_monthly_price')
                            ->label('Harga Promo Bulanan (Opsional)')
                            ->numeric()
                            ->minValue(0)
                            ->nullable()
                            ->prefix('Rp'),
                        TextInput::make('promo_yearly_price')
                            ->label('Harga Promo Tahunan (Opsional)')
                            ->numeric()
                            ->minValue(0)
                            ->nullable()
                            ->prefix('Rp'),
                        DateTimePicker::make('promo_starts_at')
                            ->label('Promo Mulai')
                            ->native(false)
                            ->seconds(false)
                            ->nullable(),
                        DateTimePicker::make('promo_ends_at')
                            ->label('Promo Berakhir')
                            ->native(false)
                            ->seconds(false)
                            ->nullable(),
                    ]),

                Section::make('Visibilitas & Urutan')
                    ->columns(3)
                    ->schema([
                        TextInput::make('sort_order')
                            ->label('Urutan Tampil')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(0),
                        Toggle::make('is_active')
                            ->label('Modul Aktif')
                            ->default(true),
                        Toggle::make('show_on_landing')
                            ->label('Tampil di Website Publik')
                            ->default(true),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema for SaasModule records.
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
                    ->label('Nama Modul')
                    ->description(static fn (SaasModule $record): string => $record->slug)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('monthly_price')
                    ->label('Harga Bulanan')
                    ->extraCellAttributes(['class' => 'tabular-nums'])
                    ->state(static function (SaasModule $record) use ($pricingService): string {
                        $resolved = $pricingService->resolveModulePricing($record, 'id');

                        return $resolved['has_active_monthly_promo']
                            ? "{$resolved['monthly_effective_formatted']} (Promo dari {$resolved['monthly_normal_formatted']})"
                            : (string) $resolved['monthly_effective_formatted'];
                    })
                    ->sortable(),
                TextColumn::make('yearly_price')
                    ->label('Harga Tahunan')
                    ->extraCellAttributes(['class' => 'tabular-nums'])
                    ->state(static function (SaasModule $record) use ($pricingService): string {
                        $resolved = $pricingService->resolveModulePricing($record, 'id');

                        return (string) $resolved['yearly_effective_formatted'];
                    }),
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
     * Register pages belonging to the SaasModule resource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListSaasModules::route('/'),
            'create' => CreateSaasModule::route('/create'),
            'edit' => EditSaasModule::route('/{record}/edit'),
        ];
    }
}
