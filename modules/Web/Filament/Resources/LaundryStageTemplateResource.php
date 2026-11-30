<?php

declare(strict_types=1);

namespace Modules\Web\Filament\Resources;

use App\Concerns\RequiresModule;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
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
use Modules\Web\Filament\Resources\LaundryStageTemplateResource\Pages\CreateLaundryStageTemplate;
use Modules\Web\Filament\Resources\LaundryStageTemplateResource\Pages\EditLaundryStageTemplate;
use Modules\Web\Filament\Resources\LaundryStageTemplateResource\Pages\ListLaundryStageTemplates;
use Modules\Web\Models\LaundryStageTemplate;
use UnitEnum;

/**
 * Tenant-scoped Filament resource for configuring customizable laundry workflow stages.
 */
class LaundryStageTemplateResource extends Resource
{
    use RequiresModule;

    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = LaundryStageTemplate::class;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedListBullet;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Tahapan Kerja Laundry';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Operasional Laundry';

    /**
     * Sort order inside the Operasional Laundry navigation group.
     */
    protected static ?int $navigationSort = 3;

    /**
     * Return the required module slug controlling access to this resource.
     */
    public static function requiredModuleSlug(): string
    {
        return 'laundry';
    }

    /**
     * Define the create/edit form schema for laundry workflow stage templates.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Konfigurasi Tahapan Laundry')
                    ->columns(2)
                    ->schema([
                        TextInput::make('code')
                            ->label('Kode Tahap')
                            ->required()
                            ->scopedUnique(ignoreRecord: true)
                            ->maxLength(50)
                            ->placeholder('WASHING'),
                        TextInput::make('name')
                            ->label('Nama Tahap')
                            ->required()
                            ->maxLength(100)
                            ->placeholder('Proses Cuci'),
                        TextInput::make('sort_order')
                            ->label('Urutan')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(0)
                            ->required(),
                        Toggle::make('is_final_stage')
                            ->label('Tahap Akhir (Siap Diambil)')
                            ->helperText('Jika aktif, perpindahan ke tahap ini menandai nota siap diambil.')
                            ->default(false),
                        Toggle::make('is_active')
                            ->label('Aktif')
                            ->default(true),
                    ]),
            ]);
    }

    /**
     * Define the table listing tenant laundry workflow stages.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('sort_order')
                    ->label('Urutan')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('code')
                    ->label('Kode')
                    ->badge()
                    ->searchable(),
                TextColumn::make('name')
                    ->label('Nama Tahap')
                    ->searchable()
                    ->sortable(),
                IconColumn::make('is_final_stage')
                    ->label('Tahap Akhir')
                    ->boolean(),
                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
            ])
            ->defaultSort('sort_order')
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Status Aktif'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    /**
     * Register the pages associated with this resource.
     *
     * @return array<string, \Filament\Resources\Pages\PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListLaundryStageTemplates::route('/'),
            'create' => CreateLaundryStageTemplate::route('/create'),
            'edit' => EditLaundryStageTemplate::route('/{record}/edit'),
        ];
    }
}

