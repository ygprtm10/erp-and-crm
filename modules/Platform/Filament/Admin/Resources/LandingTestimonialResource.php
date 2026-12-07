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
use Filament\Forms\Components\Select;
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
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Modules\Platform\Filament\Admin\Resources\LandingTestimonialResource\Pages\CreateLandingTestimonial;
use Modules\Platform\Filament\Admin\Resources\LandingTestimonialResource\Pages\EditLandingTestimonial;
use Modules\Platform\Filament\Admin\Resources\LandingTestimonialResource\Pages\ListLandingTestimonials;
use Modules\Platform\Models\LandingTestimonial;
use UnitEnum;

/**
 * Super Admin resource for managing bilingual customer testimonials.
 */
class LandingTestimonialResource extends Resource
{
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = LandingTestimonial::class;

    /**
     * Disable tenant scoping on the non-tenant Super Admin panel.
     */
    protected static bool $isScopedToTenant = false;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleBottomCenterText;

    /**
     * The navigation label shown in the Super Admin sidebar.
     */
    protected static ?string $navigationLabel = 'Testimoni';

    /**
     * The plural model label.
     */
    protected static ?string $pluralModelLabel = 'Testimoni Pelanggan';

    /**
     * The singular model label.
     */
    protected static ?string $modelLabel = 'Testimoni';

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Website & CMS';

    /**
     * Sort order inside the Website & CMS navigation group.
     */
    protected static ?int $navigationSort = 4;

    /**
     * Restrict access strictly to Super Admin users.
     */
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && (bool) $user->is_super_admin;
    }

    /**
     * Define the bilingual create/edit form schema for customer testimonials.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Profil Pemberi Testimoni')
                    ->columns(2)
                    ->schema([
                        TextInput::make('author_name')
                            ->label('Nama Lengkap')
                            ->required()
                            ->maxLength(120),
                        TextInput::make('company_name')
                            ->label('Nama Perusahaan / Usaha')
                            ->required()
                            ->maxLength(140),
                        Select::make('rating')
                            ->label('Rating Bintang')
                            ->options([
                                5 => '5 Bintang',
                                4 => '4 Bintang',
                                3 => '3 Bintang',
                                2 => '2 Bintang',
                                1 => '1 Bintang',
                            ])
                            ->default(5)
                            ->required(),
                        TextInput::make('sort_order')
                            ->label('Urutan Tampil')
                            ->numeric()
                            ->default(0)
                            ->required(),
                        FileUpload::make('avatar_path')
                            ->label('Foto Profil (Opsional)')
                            ->disk('public')
                            ->directory('landing-avatars')
                            ->image()
                            ->avatar()
                            ->maxSize(2048)
                            ->nullable()
                            ->columnSpanFull(),
                        Toggle::make('is_featured')
                            ->label('Tampilkan di Landing Utama')
                            ->default(true),
                        Toggle::make('is_active')
                            ->label('Status Aktif')
                            ->default(true),
                    ]),

                Tabs::make('Konten Testimoni (Bilingual)')
                    ->tabs([
                        Tab::make('Bahasa Indonesia')
                            ->schema([
                                TextInput::make('author_role_id')
                                    ->label('Jabatan (ID)')
                                    ->required()
                                    ->maxLength(120),
                                Textarea::make('quote_id')
                                    ->label('Kutipan Testimoni (ID)')
                                    ->required()
                                    ->rows(4),
                            ]),
                        Tab::make('English')
                            ->schema([
                                TextInput::make('author_role_en')
                                    ->label('Role / Title (EN)')
                                    ->required()
                                    ->maxLength(120),
                                Textarea::make('quote_en')
                                    ->label('Testimonial Quote (EN)')
                                    ->required()
                                    ->rows(4),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Define the listing table schema for customer testimonials.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('author_name')
                    ->label('Nama')
                    ->description(fn (LandingTestimonial $record): string => "{$record->author_role_id} — {$record->company_name}")
                    ->searchable(['author_name', 'company_name'])
                    ->sortable(),
                TextColumn::make('rating')
                    ->label('Rating')
                    ->badge()
                    ->color('warning')
                    ->formatStateUsing(fn (int $state): string => "{$state}/5"),
                IconColumn::make('is_featured')
                    ->label('Unggulan')
                    ->boolean(),
                TextColumn::make('sort_order')
                    ->label('Urutan')
                    ->sortable(),
                ToggleColumn::make('is_active')
                    ->label('Aktif'),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('Aktif'),
                TernaryFilter::make('is_featured')->label('Unggulan'),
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
     * Register pages belonging to LandingTestimonialResource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListLandingTestimonials::route('/'),
            'create' => CreateLandingTestimonial::route('/create'),
            'edit' => EditLandingTestimonial::route('/{record}/edit'),
        ];
    }
}

