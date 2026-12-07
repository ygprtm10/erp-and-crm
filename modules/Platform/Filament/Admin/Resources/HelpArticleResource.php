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
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Modules\Platform\Filament\Admin\Resources\HelpArticleResource\Pages\CreateHelpArticle;
use Modules\Platform\Filament\Admin\Resources\HelpArticleResource\Pages\EditHelpArticle;
use Modules\Platform\Filament\Admin\Resources\HelpArticleResource\Pages\ListHelpArticles;
use Modules\Platform\Models\HelpArticle;
use Modules\Platform\Models\HelpCategory;
use UnitEnum;

/**
 * Super Admin resource for authoring bilingual Help Center user guides and tracking helpfulness metrics.
 */
class HelpArticleResource extends Resource
{
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = HelpArticle::class;

    /**
     * Disable tenant scoping on the non-tenant Super Admin panel.
     */
    protected static bool $isScopedToTenant = false;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLifebuoy;

    /**
     * The navigation label shown in the Super Admin sidebar.
     */
    protected static ?string $navigationLabel = 'Artikel Pusat Bantuan';

    /**
     * The plural model label.
     */
    protected static ?string $pluralModelLabel = 'Artikel Pusat Bantuan';

    /**
     * The singular model label.
     */
    protected static ?string $modelLabel = 'Artikel Bantuan';

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Website & CMS';

    /**
     * Sort order inside the Website & CMS navigation group.
     */
    protected static ?int $navigationSort = 9;

    /**
     * Restrict access strictly to Super Admin users.
     */
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && (bool) $user->is_super_admin;
    }

    /**
     * Define the bilingual authoring form schema for HelpArticle records.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Kategori, Urutan & Status Publikasi')
                    ->columns(2)
                    ->schema([
                        Select::make('help_category_id')
                            ->label('Kategori Bantuan')
                            ->options(fn (): array => HelpCategory::query()
                                ->orderBy('sort_order')
                                ->pluck('name_id', 'id')
                                ->all())
                            ->searchable()
                            ->preload()
                            ->required(),
                        TextInput::make('slug')
                            ->label('Slug URL Panduan')
                            ->required()
                            ->alphaDash()
                            ->unique(ignoreRecord: true)
                            ->maxLength(180),
                        TextInput::make('sort_order')
                            ->label('Urutan Tampil')
                            ->numeric()
                            ->default(0)
                            ->required(),
                        Toggle::make('is_popular')
                            ->label('Tandai Artikel Populer')
                            ->default(false)
                            ->inline(false),
                        Toggle::make('is_published')
                            ->label('Terbitkan Panduan')
                            ->default(true)
                            ->inline(false),
                        FileUpload::make('cover_image_path')
                            ->label('Gambar Ilustrasi Panduan (Opsional)')
                            ->disk('public')
                            ->directory('help-covers')
                            ->image()
                            ->imageEditor()
                            ->maxSize(4096)
                            ->nullable()
                            ->columnSpanFull(),
                    ]),

                Tabs::make('Konten Panduan (Bilingual)')
                    ->tabs([
                        Tab::make('Bahasa Indonesia')
                            ->schema([
                                TextInput::make('title_id')
                                    ->label('Judul Panduan (ID)')
                                    ->required()
                                    ->maxLength(220)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (Get $get, Set $set, ?string $state): void {
                                        if (blank($get('slug')) && filled($state)) {
                                            $set('slug', Str::slug($state));
                                        }
                                    }),
                                Textarea::make('summary_id')
                                    ->label('Ringkasan Singkat (ID)')
                                    ->rows(2)
                                    ->nullable(),
                                RichEditor::make('content_id')
                                    ->label('Isi Panduan Lengkap (ID)')
                                    ->required()
                                    ->fileAttachmentsDisk('public')
                                    ->fileAttachmentsDirectory('help-attachments')
                                    ->columnSpanFull(),
                            ]),
                        Tab::make('English')
                            ->schema([
                                TextInput::make('title_en')
                                    ->label('Guide Title (EN)')
                                    ->required()
                                    ->maxLength(220),
                                Textarea::make('summary_en')
                                    ->label('Short Summary (EN)')
                                    ->rows(2)
                                    ->nullable(),
                                RichEditor::make('content_en')
                                    ->label('Full Guide Body (EN)')
                                    ->required()
                                    ->fileAttachmentsDisk('public')
                                    ->fileAttachmentsDirectory('help-attachments')
                                    ->columnSpanFull(),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Define the listing table schema with helpfulness feedback counters and live guide link.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('title_id')
                    ->label('Judul Panduan')
                    ->limit(55)
                    ->description(fn (HelpArticle $record): string => $record->slug)
                    ->searchable(['title_id', 'title_en', 'slug'])
                    ->sortable(),
                TextColumn::make('category.name_id')
                    ->label('Kategori')
                    ->badge()
                    ->color('info')
                    ->sortable(),
                IconColumn::make('is_popular')
                    ->label('Populer')
                    ->boolean(),
                ToggleColumn::make('is_published')
                    ->label('Terbit'),
                TextColumn::make('helpful_stats')
                    ->label('Membantu (Ya / Tidak)')
                    ->badge()
                    ->color('success')
                    ->getStateUsing(fn (HelpArticle $record): string => "{$record->helpful_yes_count} Ya / {$record->helpful_no_count} Tidak"),
                TextColumn::make('views_count')
                    ->label('Views')
                    ->numeric()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('help_category_id')
                    ->label('Kategori')
                    ->relationship('category', 'name_id'),
                TernaryFilter::make('is_popular')->label('Artikel Populer'),
                TernaryFilter::make('is_published')->label('Status Terbit'),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('viewGuide')
                        ->label('Lihat Panduan')
                        ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                        ->color('gray')
                        ->url(
                            fn (HelpArticle $record): string => url('/bantuan/'.($record->category?->slug ?? 'umum').'/'.$record->slug),
                            shouldOpenInNewTab: true,
                        )
                        ->visible(fn (HelpArticle $record): bool => (bool) $record->is_published && (bool) ($record->category?->is_active ?? false)),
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
     * Register pages belonging to HelpArticleResource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListHelpArticles::route('/'),
            'create' => CreateHelpArticle::route('/create'),
            'edit' => EditHelpArticle::route('/{record}/edit'),
        ];
    }
}

