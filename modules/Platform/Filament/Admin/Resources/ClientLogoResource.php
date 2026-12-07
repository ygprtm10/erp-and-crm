<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources;

use App\Models\User;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Modules\Platform\Filament\Admin\Resources\ClientLogoResource\Pages\CreateClientLogo;
use Modules\Platform\Filament\Admin\Resources\ClientLogoResource\Pages\EditClientLogo;
use Modules\Platform\Filament\Admin\Resources\ClientLogoResource\Pages\ListClientLogos;
use Modules\Platform\Models\LandingClientLogo;
use UnitEnum;

/**
 * Super Admin resource for managing client and SME partner logos shown in the social proof strip.
 */
class ClientLogoResource extends Resource
{
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = LandingClientLogo::class;

    /**
     * Disable tenant scoping on the non-tenant Super Admin panel.
     */
    protected static bool $isScopedToTenant = false;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice;

    /**
     * The navigation label shown in the Super Admin sidebar.
     */
    protected static ?string $navigationLabel = 'Logo Klien & Partner';

    /**
     * The plural model label.
     */
    protected static ?string $pluralModelLabel = 'Logo Klien & Partner';

    /**
     * The singular model label.
     */
    protected static ?string $modelLabel = 'Logo Klien';

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Website & CMS';

    /**
     * Sort order inside the Website & CMS navigation group.
     */
    protected static ?int $navigationSort = 3;

    /**
     * Restrict access strictly to Super Admin users.
     */
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && (bool) $user->is_super_admin;
    }

    /**
     * Define the create/edit form schema for LandingClientLogo records.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Detail Logo Klien / UMKM')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Nama Perusahaan / UMKM')
                            ->required()
                            ->maxLength(120),
                        TextInput::make('industry')
                            ->label('Industri / Bidang Usaha')
                            ->placeholder('Contoh: Retail, Properti & Kost, F&B')
                            ->maxLength(80)
                            ->nullable(),
                        FileUpload::make('logo_path')
                            ->label('File Logo (PNG/SVG/WebP Transparan)')
                            ->disk('public')
                            ->directory('landing-logos')
                            ->image()
                            ->maxSize(2048)
                            ->nullable()
                            ->helperText('Disarankan ukuran horizontal 320x100 px latar transparan. Jika kosong, website menampilkan kotak placeholder logo.')
                            ->columnSpanFull(),
                        TextInput::make('website_url')
                            ->label('URL Website Klien (Opsional)')
                            ->url()
                            ->maxLength(255)
                            ->nullable(),
                        TextInput::make('sort_order')
                            ->label('Urutan Tampil')
                            ->numeric()
                            ->default(0)
                            ->required(),
                        Toggle::make('is_active')
                            ->label('Aktif Ditampilkan')
                            ->default(true)
                            ->required(),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema for LandingClientLogo records.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                ImageColumn::make('logo_path')
                    ->label('Logo')
                    ->disk('public')
                    ->height(32)
                    ->placeholder('Placeholder'),
                TextColumn::make('name')
                    ->label('Nama Perusahaan')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('industry')
                    ->label('Industri')
                    ->badge()
                    ->color('gray')
                    ->placeholder('-'),
                TextColumn::make('sort_order')
                    ->label('Urutan')
                    ->sortable(),
                ToggleColumn::make('is_active')
                    ->label('Aktif'),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Status Aktif'),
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
     * Register pages belonging to ClientLogoResource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListClientLogos::route('/'),
            'create' => CreateClientLogo::route('/create'),
            'edit' => EditClientLogo::route('/{record}/edit'),
        ];
    }
}

