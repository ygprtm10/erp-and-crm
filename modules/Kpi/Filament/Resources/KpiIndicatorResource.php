<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Resources;

use App\Concerns\RequiresModule;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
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
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Modules\Kpi\Enums\KpiMetricType;
use Modules\Kpi\Filament\Resources\KpiIndicatorResource\Pages\CreateKpiIndicator;
use Modules\Kpi\Filament\Resources\KpiIndicatorResource\Pages\EditKpiIndicator;
use Modules\Kpi\Filament\Resources\KpiIndicatorResource\Pages\ListKpiIndicators;
use Modules\Kpi\Filament\Support\KpiLabels;
use Modules\Kpi\Models\KpiIndicator;
use UnitEnum;

/**
 * Tenant-scoped Filament resource for managing master KPI indicators, weights, and auto/manual metric sources.
 */
class KpiIndicatorResource extends Resource
{
    use RequiresModule;

    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = KpiIndicator::class;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Indikator KPI';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'KPI & Performa';

    /**
     * Sort order inside the KPI & Performa navigation group.
     */
    protected static ?int $navigationSort = 2;

    /**
     * Return the required module slug controlling access to this resource.
     */
    public static function requiredModuleSlug(): string
    {
        return 'kpi';
    }

    /**
     * Define the KPI indicator create/edit form schema.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Definisi Indikator KPI')
                    ->columns(2)
                    ->schema([
                        TextInput::make('code')
                            ->label('Kode Indikator')
                            ->required()
                            ->scopedUnique(ignoreRecord: true)
                            ->maxLength(50),
                        TextInput::make('name')
                            ->label('Nama Indikator')
                            ->required()
                            ->maxLength(150),
                        Select::make('department_id')
                            ->label('Departemen (Opsional)')
                            ->relationship('department', 'name')
                            ->searchable()
                            ->preload()
                            ->nullable()
                            ->helperText('Kosongkan jika indikator berlaku untuk semua departemen.'),
                        Select::make('position_id')
                            ->label('Jabatan (Opsional)')
                            ->relationship('position', 'name')
                            ->searchable()
                            ->preload()
                            ->nullable()
                            ->helperText('Kosongkan jika indikator berlaku untuk semua jabatan.'),
                        Select::make('metric_type')
                            ->label('Sumber & Tipe Metrik')
                            ->required()
                            ->default(KpiMetricType::ManualPercentage->value)
                            ->options(KpiLabels::metricTypeOptions())
                            ->helperText('Metrik Otomatis menarik data realisasi langsung dari modul Transaction (Omzet) atau HRIS (Absensi). Metrik Manual diinput oleh penilai pada evaluasi.'),
                        TextInput::make('unit')
                            ->label('Satuan')
                            ->required()
                            ->default('%')
                            ->maxLength(20),
                        TextInput::make('default_weight')
                            ->label('Bobot Default')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->maxValue(100)
                            ->suffix('%'),
                        TextInput::make('default_target')
                            ->label('Target Default')
                            ->numeric()
                            ->required()
                            ->minValue(0),
                        Toggle::make('is_higher_better')
                            ->label('Semakin Tinggi Semakin Baik')
                            ->default(true)
                            ->helperText('Nonaktifkan jika angka realisasi lebih kecil menandakan performa lebih baik (misal jumlah komplain/kesalahan).'),
                        Toggle::make('is_active')
                            ->label('Status Aktif')
                            ->default(true),
                        Textarea::make('description')
                            ->label('Deskripsi Indikator')
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Define the KPI indicators listing table schema and filters.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('code')
            ->columns([
                TextColumn::make('code')
                    ->label('Kode')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->label('Nama Indikator')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('department.name')
                    ->label('Departemen')
                    ->placeholder('Semua')
                    ->toggleable(),
                TextColumn::make('position.name')
                    ->label('Jabatan')
                    ->placeholder('Semua')
                    ->toggleable(),
                TextColumn::make('metric_type')
                    ->label('Tipe Metrik')
                    ->badge()
                    ->formatStateUsing(static fn (KpiMetricType $state): string => KpiLabels::metricTypeLabel($state))
                    ->color(static fn (KpiMetricType $state): string => KpiLabels::metricTypeColor($state)),
                TextColumn::make('sync_source_mode')
                    ->label('Sumber Data')
                    ->badge()
                    ->state(static fn (KpiIndicator $record): string => $record->metric_type->isAutoSynced() ? 'Otomatis' : 'Manual')
                    ->color(static fn (KpiIndicator $record): string => $record->metric_type->isAutoSynced() ? 'info' : 'gray'),
                TextColumn::make('default_weight')
                    ->label('Bobot')
                    ->numeric(2)
                    ->suffix('%')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('default_target')
                    ->label('Target')
                    ->numeric(2)
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('unit')
                    ->label('Satuan'),
                IconColumn::make('is_higher_better')
                    ->label('Higher Better')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('department_id')
                    ->label('Departemen')
                    ->relationship('department', 'name'),
                SelectFilter::make('position_id')
                    ->label('Jabatan')
                    ->relationship('position', 'name'),
                SelectFilter::make('metric_type')
                    ->label('Tipe Metrik')
                    ->options(KpiLabels::metricTypeOptions()),
                TernaryFilter::make('is_active')
                    ->label('Status Aktif'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    /**
     * Register the pages belonging to this resource.
     *
     * @return array<string, \Filament\Resources\Pages\PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListKpiIndicators::route('/'),
            'create' => CreateKpiIndicator::route('/create'),
            'edit' => EditKpiIndicator::route('/{record}/edit'),
        ];
    }
}

