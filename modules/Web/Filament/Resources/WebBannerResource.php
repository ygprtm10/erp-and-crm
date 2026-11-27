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
use Modules\Web\Filament\Resources\WebBannerResource\Pages\CreateWebBanner;
use Modules\Web\Filament\Resources\WebBannerResource\Pages\EditWebBanner;
use Modules\Web\Filament\Resources\WebBannerResource\Pages\ListWebBanners;
use Modules\Web\Models\WebBanner;
use UnitEnum;

/**
 * Tenant-scoped Filament resource for managing storefront promotional banners.
 */
class WebBannerResource extends Resource
{
    use RequiresModule;

    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = WebBanner::class;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Banner Storefront';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Web & Katalog';

    /**
     * Sort order inside the Web & Katalog navigation group.
     */
    protected static ?int $navigationSort = 2;

    /**
     * Return the required module slug controlling access to this resource.
     */
    public static function requiredModuleSlug(): string
    {
        return 'web';
    }

    /**
     * Define the create/edit form schema for storefront banners.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Detail Banner & Highlight')
                    ->columns(2)
                    ->schema([
                        TextInput::make('title')
                            ->label('Judul Banner')
                            ->required()
                            ->maxLength(150),
                        TextInput::make('sort_order')
                            ->label('Urutan Tampil')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(0)
                            ->required(),
                        TextInput::make('subtitle')
                            ->label('Subjudul / Deskripsi Singkat')
                            ->maxLength(255)
                            ->columnSpanFull(),
                        TextInput::make('image_path')
                            ->label('Path / URL Gambar (Opsional)')
                            ->maxLength(255)
                            ->columnSpanFull(),
                        TextInput::make('cta_label')
                            ->label('Label Tombol CTA')
                            ->maxLength(60)
                            ->placeholder('Lihat Katalog'),
                        TextInput::make('cta_url')
                            ->label('URL / Anchor Tujuan CTA')
                            ->maxLength(255)
                            ->placeholder('#katalog'),
                        Toggle::make('is_active')
                            ->label('Aktif Ditampilkan')
                            ->default(true)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Define the table listing configured storefront banners.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('sort_order')
                    ->label('Urutan')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('title')
                    ->label('Judul')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('subtitle')
                    ->label('Subjudul')
                    ->limit(45)
                    ->placeholder('-'),
                TextColumn::make('cta_label')
                    ->label('Tombol CTA')
                    ->placeholder('-'),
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
            'index' => ListWebBanners::route('/'),
            'create' => CreateWebBanner::route('/create'),
            'edit' => EditWebBanner::route('/{record}/edit'),
        ];
    }
}

