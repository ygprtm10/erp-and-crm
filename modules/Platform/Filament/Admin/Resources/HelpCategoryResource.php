<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources;

use App\Models\User;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Modules\Platform\Filament\Admin\Resources\HelpCategoryResource\Pages\CreateHelpCategory;
use Modules\Platform\Filament\Admin\Resources\HelpCategoryResource\Pages\EditHelpCategory;
use Modules\Platform\Filament\Admin\Resources\HelpCategoryResource\Pages\ListHelpCategories;
use Modules\Platform\Models\HelpCategory;
use UnitEnum;

/**
 * Super Admin resource for managing bilingual Help Center categories.
 */
class HelpCategoryResource extends Resource
{
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = HelpCategory::class;

    /**
     * Disable tenant scoping on the non-tenant Super Admin panel.
     */
    protected static bool $isScopedToTenant = false;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    /**
     * The navigation label shown in the Super Admin sidebar.
     */
    protected static ?string $navigationLabel = 'Kategori Bantuan';

    /**
     * The plural model label.
     */
    protected static ?string $pluralModelLabel = 'Kategori Pusat Bantuan';

    /**
     * The singular model label.
     */
    protected static ?string $modelLabel = 'Kategori Bantuan';

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Website & CMS';

    /**
     * Sort order inside the Website & CMS navigation group.
     */
    protected static ?int $navigationSort = 8;

    /**
     * Restrict access strictly to Super Admin users.
     */
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && (bool) $user->is_super_admin;
    }

    /**
     * Define the bilingual create/edit form schema for HelpCategory records.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Konfigurasi Kategori Bantuan')
                    ->columns(2)
                    ->schema([
                        TextInput::make('slug')
                            ->label('Slug URL')
                            ->required()
                            ->alphaDash()
                            ->unique(ignoreRecord: true)
                            ->maxLength(120),
                        Select::make('icon')
                            ->label('Ikon Kategori')
                            ->options([
                                'heroicon-o-rocket-launch' => 'Rocket (Memulai & Akun)',
                                'heroicon-o-credit-card' => 'Credit Card (Penjualan & /pay)',
                                'heroicon-o-shopping-bag' => 'Shopping Bag (Kasir POS & Stok)',
                                'heroicon-o-chart-bar' => 'Chart Bar (Akuntansi & Laporan)',
                                'heroicon-o-book-open' => 'Book Open (Panduan Umum)',
                                'heroicon-o-cog-6-tooth' => 'Settings (Pengaturan & Staf)',
                                'heroicon-o-shield-check' => 'Shield Check (Keamanan & BYOG)',
                            ])
                            ->default('heroicon-o-book-open')
                            ->required(),
                        TextInput::make('sort_order')
                            ->label('Urutan Tampil')
                            ->numeric()
                            ->default(0)
                            ->required(),
                        Toggle::make('is_active')
                            ->label('Aktif')
                            ->default(true)
                            ->inline(false),
                    ]),

                Tabs::make('Judul & Deskripsi Kategori (Bilingual)')
                    ->tabs([
                        Tab::make('Bahasa Indonesia')
                            ->schema([
                                TextInput::make('name_id')
                                    ->label('Nama Kategori (ID)')
                                    ->required()
                                    ->maxLength(120)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (Get $get, Set $set, ?string $state): void {
                                        if (blank($get('slug')) && filled($state)) {
                                            $set('slug', Str::slug($state));
                                        }
                                    }),
                                Textarea::make('description_id')
                                    ->label('Deskripsi Singkat (ID)')
                                    ->rows(3)
                                    ->nullable(),
                            ]),
                        Tab::make('English')
                            ->schema([
                                TextInput::make('name_en')
                                    ->label('Category Name (EN)')
                                    ->required()
                                    ->maxLength(120),
                                Textarea::make('description_en')
                                    ->label('Short Description (EN)')
                                    ->rows(3)
                                    ->nullable(),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Define the listing table schema for HelpCategory records.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('name_id')
                    ->label('Nama Kategori')
                    ->description(fn (HelpCategory $record): string => $record->name_en)
                    ->searchable(['name_id', 'name_en', 'slug'])
                    ->sortable(),
                TextColumn::make('slug')
                    ->label('Slug')
                    ->badge()
                    ->color('gray'),
                TextColumn::make('articles_count')
                    ->label('Jumlah Panduan')
                    ->counts('articles')
                    ->badge()
                    ->color('info'),
                TextColumn::make('sort_order')
                    ->label('Urutan')
                    ->sortable(),
                ToggleColumn::make('is_active')
                    ->label('Aktif'),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('Aktif'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * Register pages belonging to HelpCategoryResource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListHelpCategories::route('/'),
            'create' => CreateHelpCategory::route('/create'),
            'edit' => EditHelpCategory::route('/{record}/edit'),
        ];
    }
}

