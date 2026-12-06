<?php

declare(strict_types=1);

namespace Modules\Core\Filament\Resources;

use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use Modules\Core\Filament\Resources\TagResource\Pages\CreateTag;
use Modules\Core\Filament\Resources\TagResource\Pages\EditTag;
use Modules\Core\Filament\Resources\TagResource\Pages\ListTags;
use Modules\Core\Models\Tag;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use UnitEnum;

/**
 * Tenant-scoped Tag / Division master resource available across all tenants for cross-module reporting.
 */
class TagResource extends Resource
{
    use RequiresCompanyPermission;

    /**
     * Return the CompanyPermission required to manage reporting Tags / Divisions.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManageTags;
    }
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = Tag::class;

    /**
     * Preserve a clean /tags slug inside the tenant panel.
     */
    protected static ?string $slug = 'tags';

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    /**
     * The sidebar navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Tag / Divisi';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Langganan & Pengaturan';

    /**
     * Sort order inside the Langganan & Pengaturan navigation group.
     */
    protected static ?int $navigationSort = 5;

    /**
     * Return the Indonesian plural resource label.
     */
    public static function getPluralModelLabel(): string
    {
        return 'Tag / Divisi';
    }

    /**
     * Return the Indonesian singular model label.
     */
    public static function getModelLabel(): string
    {
        return 'Tag / Divisi';
    }

    /**
     * Define the create/edit form schema for Tag records.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Detail Tag / Divisi')
                    ->description('Gunakan Tag / Divisi untuk memisahkan unit usaha atau proyek pada transaksi, biaya, jurnal, dan Laporan Laba Rugi.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Nama Tag / Divisi')
                            ->required()
                            ->maxLength(100)
                            ->live(onBlur: true)
                            ->afterStateUpdated(static function (?string $state, Set $set): void {
                                $set('slug', Str::slug((string) $state));
                            }),
                        TextInput::make('slug')
                            ->label('Slug')
                            ->required()
                            ->scopedUnique(ignoreRecord: true)
                            ->maxLength(120),
                        Select::make('color')
                            ->label('Warna Badge')
                            ->required()
                            ->default('primary')
                            ->options(Tag::COLOR_OPTIONS),
                        Toggle::make('is_active')
                            ->label('Status Aktif')
                            ->default(true)
                            ->inline(false),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema for Tag records.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->label('Tag / Divisi')
                    ->badge()
                    ->color(static fn (Tag $record): string => $record->color ?: 'primary')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('slug')
                    ->label('Slug')
                    ->fontFamily('mono')
                    ->searchable(),
                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->label('Diperbarui')
                    ->dateTime()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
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
     * Register Filament pages belonging to TagResource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListTags::route('/'),
            'create' => CreateTag::route('/create'),
            'edit' => EditTag::route('/{record}/edit'),
        ];
    }
}

