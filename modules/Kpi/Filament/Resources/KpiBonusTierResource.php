<?php

declare(strict_types=1);

namespace Modules\Kpi\Filament\Resources;

use App\Concerns\RequiresModule;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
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
use Modules\Kpi\Enums\KpiBonusType;
use Modules\Kpi\Filament\Resources\KpiBonusTierResource\Pages\CreateKpiBonusTier;
use Modules\Kpi\Filament\Resources\KpiBonusTierResource\Pages\EditKpiBonusTier;
use Modules\Kpi\Filament\Resources\KpiBonusTierResource\Pages\ListKpiBonusTiers;
use Modules\Kpi\Filament\Support\KpiLabels;
use Modules\Kpi\Models\KpiBonusTier;
use UnitEnum;

/**
 * Tenant-scoped Filament resource for configuring KPI score ranges, grade badges, and bonus payout tiers.
 */
class KpiBonusTierResource extends Resource
{
    use RequiresModule;

    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = KpiBonusTier::class;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTrophy;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Skema Bonus & Grade';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'KPI & Performa';

    /**
     * Sort order inside the KPI & Performa navigation group.
     */
    protected static ?int $navigationSort = 3;

    /**
     * Return the required module slug controlling access to this resource.
     */
    public static function requiredModuleSlug(): string
    {
        return 'kpi';
    }

    /**
     * Define the KPI bonus tier create/edit form schema.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Skema Grade & Bonus KPI')
                    ->columns(2)
                    ->schema([
                        TextInput::make('grade')
                            ->label('Grade')
                            ->required()
                            ->maxLength(5)
                            ->placeholder('A'),
                        Select::make('bonus_type')
                            ->label('Tipe Bonus')
                            ->required()
                            ->default(KpiBonusType::PercentageOfBaseSalary->value)
                            ->options(KpiLabels::bonusTypeOptions()),
                        TextInput::make('min_score')
                            ->label('Skor Minimum')
                            ->numeric()
                            ->required()
                            ->minValue(0),
                        TextInput::make('max_score')
                            ->label('Skor Maksimum')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->gte('min_score'),
                        TextInput::make('bonus_value')
                            ->label('Nilai Bonus (% atau IDR)')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->helperText('Isi persentase gaji pokok (misal 15 untuk 15%) atau nominal rupiah untuk tipe Nominal Tetap.'),
                        Toggle::make('is_active')
                            ->label('Status Aktif')
                            ->default(true),
                    ]),
            ]);
    }

    /**
     * Define the KPI bonus tiers listing table schema and filters.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('min_score', 'desc')
            ->columns([
                TextColumn::make('grade')
                    ->label('Grade')
                    ->badge()
                    ->color(static fn (?string $state): string => KpiLabels::gradeColor($state))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('min_score')
                    ->label('Skor Minimum')
                    ->numeric(2)
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('max_score')
                    ->label('Skor Maksimum')
                    ->numeric(2)
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums']),
                TextColumn::make('bonus_type')
                    ->label('Tipe Bonus')
                    ->badge()
                    ->formatStateUsing(static fn (KpiBonusType $state): string => KpiLabels::bonusTypeLabel($state))
                    ->color(static fn (KpiBonusType $state): string => $state === KpiBonusType::PercentageOfBaseSalary ? 'info' : 'primary'),
                TextColumn::make('bonus_value')
                    ->label('Nilai Bonus')
                    ->formatStateUsing(static fn (KpiBonusTier $record): string => $record->bonus_type === KpiBonusType::PercentageOfBaseSalary
                        ? number_format((float) $record->bonus_value, 2, ',', '.').'%'
                        : KpiLabels::formatRupiah((string) $record->bonus_value))
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums']),
                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('bonus_type')
                    ->label('Tipe Bonus')
                    ->options(KpiLabels::bonusTypeOptions()),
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
            'index' => ListKpiBonusTiers::route('/'),
            'create' => CreateKpiBonusTier::route('/create'),
            'edit' => EditKpiBonusTier::route('/{record}/edit'),
        ];
    }
}

