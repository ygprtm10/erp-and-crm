<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources;

use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\RichEditor;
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
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Modules\Platform\Enums\BlogPostStatus;
use Modules\Platform\Filament\Admin\Resources\BlogPostResource\Pages\CreateBlogPost;
use Modules\Platform\Filament\Admin\Resources\BlogPostResource\Pages\EditBlogPost;
use Modules\Platform\Filament\Admin\Resources\BlogPostResource\Pages\ListBlogPosts;
use Modules\Platform\Models\BlogCategory;
use Modules\Platform\Models\BlogPost;
use UnitEnum;

/**
 * Super Admin resource for authoring and publishing bilingual SEO blog articles.
 */
class BlogPostResource extends Resource
{
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = BlogPost::class;

    /**
     * Disable tenant scoping on the non-tenant Super Admin panel.
     */
    protected static bool $isScopedToTenant = false;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedNewspaper;

    /**
     * The navigation label shown in the Super Admin sidebar.
     */
    protected static ?string $navigationLabel = 'Artikel Blog';

    /**
     * The plural model label.
     */
    protected static ?string $pluralModelLabel = 'Artikel Blog';

    /**
     * The singular model label.
     */
    protected static ?string $modelLabel = 'Artikel Blog';

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Website & CMS';

    /**
     * Sort order inside the Website & CMS navigation group.
     */
    protected static ?int $navigationSort = 7;

    /**
     * Restrict access strictly to Super Admin users.
     */
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && (bool) $user->is_super_admin;
    }

    /**
     * Define the professional bilingual SEO authoring form schema for BlogPost records.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Publikasi, Kategori & Cover')
                    ->columns(2)
                    ->schema([
                        Select::make('blog_category_id')
                            ->label('Kategori Blog')
                            ->options(fn (): array => BlogCategory::query()
                                ->orderBy('sort_order')
                                ->pluck('name_id', 'id')
                                ->all())
                            ->searchable()
                            ->preload()
                            ->required(),
                        Select::make('author_id')
                            ->label('Penulis')
                            ->options(fn (): array => User::query()
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->default(fn (): ?int => Auth::id())
                            ->searchable()
                            ->nullable(),
                        TextInput::make('slug')
                            ->label('Slug URL SEO')
                            ->required()
                            ->alphaDash()
                            ->unique(ignoreRecord: true)
                            ->maxLength(180)
                            ->helperText('Otomatis terbentuk dari judul Bahasa Indonesia, dapat disesuaikan untuk optimasi SEO.'),
                        Select::make('status')
                            ->label('Status Publikasi')
                            ->options(BlogPostStatus::options())
                            ->default(BlogPostStatus::Draft->value)
                            ->required(),
                        DateTimePicker::make('published_at')
                            ->label('Tanggal & Waktu Terbit')
                            ->seconds(false)
                            ->nullable()
                            ->helperText('Wajib diisi untuk status Terjadwal; otomatis diisi sekarang bila Terbit.'),
                        Toggle::make('is_featured')
                            ->label('Artikel Unggulan (Featured)')
                            ->default(false)
                            ->inline(false),
                        FileUpload::make('cover_image_path')
                            ->label('Cover Image Artikel')
                            ->disk('public')
                            ->directory('blog-covers')
                            ->image()
                            ->imageEditor()
                            ->maxSize(4096)
                            ->nullable()
                            ->helperText('Ukuran rekomendasi 1200x630 px (16:9). Jika kosong, website menampilkan placeholder rapi.')
                            ->columnSpanFull(),
                    ]),

                Tabs::make('Konten Artikel (Bilingual)')
                    ->tabs([
                        Tab::make('Bahasa Indonesia')
                            ->schema([
                                TextInput::make('title_id')
                                    ->label('Judul Artikel (ID)')
                                    ->required()
                                    ->maxLength(220)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (Get $get, Set $set, ?string $state): void {
                                        if (blank($get('slug')) && filled($state)) {
                                            $set('slug', Str::slug($state));
                                        }
                                    }),
                                Textarea::make('excerpt_id')
                                    ->label('Ringkasan / Excerpt (ID)')
                                    ->required()
                                    ->rows(3),
                                RichEditor::make('content_id')
                                    ->label('Isi Artikel (ID)')
                                    ->required()
                                    ->fileAttachmentsDisk('public')
                                    ->fileAttachmentsDirectory('blog-attachments')
                                    ->columnSpanFull(),
                            ]),
                        Tab::make('English')
                            ->schema([
                                TextInput::make('title_en')
                                    ->label('Article Title (EN)')
                                    ->required()
                                    ->maxLength(220),
                                Textarea::make('excerpt_en')
                                    ->label('Summary / Excerpt (EN)')
                                    ->required()
                                    ->rows(3),
                                RichEditor::make('content_en')
                                    ->label('Article Body (EN)')
                                    ->required()
                                    ->fileAttachmentsDisk('public')
                                    ->fileAttachmentsDirectory('blog-attachments')
                                    ->columnSpanFull(),
                            ]),
                    ])
                    ->columnSpanFull(),

                Section::make('SEO Meta (Opsional — Fallback ke Judul & Ringkasan)')
                    ->collapsible()
                    ->collapsed()
                    ->columns(2)
                    ->schema([
                        TextInput::make('meta_title_id')
                            ->label('SEO Meta Title (ID)')
                            ->maxLength(160)
                            ->nullable(),
                        TextInput::make('meta_title_en')
                            ->label('SEO Meta Title (EN)')
                            ->maxLength(160)
                            ->nullable(),
                        Textarea::make('meta_description_id')
                            ->label('SEO Meta Description (ID)')
                            ->rows(2)
                            ->nullable(),
                        Textarea::make('meta_description_en')
                            ->label('SEO Meta Description (EN)')
                            ->rows(2)
                            ->nullable(),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema for BlogPost records with status/category filters and live preview action.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('published_at', 'desc')
            ->columns([
                ImageColumn::make('cover_image_path')
                    ->label('Cover')
                    ->disk('public')
                    ->width(64)
                    ->height(40)
                    ->placeholder('No Cover'),
                TextColumn::make('title_id')
                    ->label('Judul Artikel')
                    ->limit(55)
                    ->description(fn (BlogPost $record): string => '/blog/'.$record->slug)
                    ->searchable(['title_id', 'title_en', 'slug'])
                    ->sortable(),
                TextColumn::make('category.name_id')
                    ->label('Kategori')
                    ->badge()
                    ->color('info')
                    ->sortable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (BlogPostStatus|string $state): string => $state instanceof BlogPostStatus
                        ? $state->label()
                        : (BlogPostStatus::tryFrom($state)?->label() ?? $state))
                    ->color(fn (BlogPostStatus|string $state): string => $state instanceof BlogPostStatus
                        ? $state->color()
                        : (BlogPostStatus::tryFrom($state)?->color() ?? 'gray')),
                IconColumn::make('is_featured')
                    ->label('Unggulan')
                    ->boolean(),
                TextColumn::make('reading_time_minutes')
                    ->label('Baca')
                    ->suffix(' mnt')
                    ->sortable(),
                TextColumn::make('views_count')
                    ->label('Views')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('published_at')
                    ->label('Terbit')
                    ->dateTime('d M Y H:i')
                    ->placeholder('-')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(BlogPostStatus::options()),
                SelectFilter::make('blog_category_id')
                    ->label('Kategori')
                    ->relationship('category', 'name_id'),
                TernaryFilter::make('is_featured')
                    ->label('Artikel Unggulan'),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('viewOnWebsite')
                        ->label('Lihat di Website')
                        ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                        ->color('gray')
                        ->url(
                            fn (BlogPost $record): string => url('/blog/'.$record->slug),
                            shouldOpenInNewTab: true,
                        )
                        ->visible(fn (BlogPost $record): bool => $record->isPubliclyVisible()),
                    EditAction::make(),
                    DeleteAction::make(),
                ])
                    ->label('Aksi')
                    ->tooltip('Aksi')
                    ->icon(Heroicon::OutlinedEllipsisVertical)
                    ->color('gray')
                    ->dropdownPlacement('bottom-end'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * Register pages belonging to BlogPostResource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListBlogPosts::route('/'),
            'create' => CreateBlogPost::route('/create'),
            'edit' => EditBlogPost::route('/{record}/edit'),
        ];
    }
}

