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
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Modules\Platform\Enums\FaqPlacement;
use Modules\Platform\Filament\Admin\Resources\LandingFaqResource\Pages\CreateLandingFaq;
use Modules\Platform\Filament\Admin\Resources\LandingFaqResource\Pages\EditLandingFaq;
use Modules\Platform\Filament\Admin\Resources\LandingFaqResource\Pages\ListLandingFaqs;
use Modules\Platform\Models\LandingFaq;
use UnitEnum;

/**
 * Super Admin resource for managing bilingual website and pricing FAQs.
 */
class LandingFaqResource extends Resource
{
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = LandingFaq::class;

    /**
     * Disable tenant scoping on the non-tenant Super Admin panel.
     */
    protected static bool $isScopedToTenant = false;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQuestionMarkCircle;

    /**
     * The navigation label shown in the Super Admin sidebar.
     */
    protected static ?string $navigationLabel = 'FAQ Website';

    /**
     * The plural model label.
     */
    protected static ?string $pluralModelLabel = 'FAQ Website';

    /**
     * The singular model label.
     */
    protected static ?string $modelLabel = 'FAQ';

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Website & CMS';

    /**
     * Sort order inside the Website & CMS navigation group.
     */
    protected static ?int $navigationSort = 5;

    /**
     * Restrict access strictly to Super Admin users.
     */
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && (bool) $user->is_super_admin;
    }

    /**
     * Define the bilingual create/edit form schema for LandingFaq records.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Penempatan & Urutan FAQ')
                    ->columns(3)
                    ->schema([
                        Select::make('placement')
                            ->label('Tampilkan di Halaman')
                            ->options(FaqPlacement::options())
                            ->default(FaqPlacement::Both->value)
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

                Tabs::make('Pertanyaan & Jawaban (Bilingual)')
                    ->tabs([
                        Tab::make('Bahasa Indonesia')
                            ->schema([
                                TextInput::make('question_id')
                                    ->label('Pertanyaan (ID)')
                                    ->required()
                                    ->maxLength(255),
                                Textarea::make('answer_id')
                                    ->label('Jawaban (ID)')
                                    ->required()
                                    ->rows(4),
                            ]),
                        Tab::make('English')
                            ->schema([
                                TextInput::make('question_en')
                                    ->label('Question (EN)')
                                    ->required()
                                    ->maxLength(255),
                                Textarea::make('answer_en')
                                    ->label('Answer (EN)')
                                    ->required()
                                    ->rows(4),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Define the listing table schema for LandingFaq records.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('question_id')
                    ->label('Pertanyaan')
                    ->limit(70)
                    ->searchable(['question_id', 'question_en'])
                    ->sortable(),
                TextColumn::make('placement')
                    ->label('Penempatan')
                    ->badge()
                    ->formatStateUsing(fn (FaqPlacement|string $state): string => $state instanceof FaqPlacement
                        ? $state->label()
                        : (FaqPlacement::tryFrom($state)?->label() ?? $state))
                    ->color(fn (FaqPlacement|string $state): string => $state instanceof FaqPlacement
                        ? $state->color()
                        : (FaqPlacement::tryFrom($state)?->color() ?? 'gray')),
                TextColumn::make('sort_order')
                    ->label('Urutan')
                    ->sortable(),
                ToggleColumn::make('is_active')
                    ->label('Aktif'),
            ])
            ->filters([
                SelectFilter::make('placement')
                    ->label('Penempatan')
                    ->options(FaqPlacement::options()),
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
     * Register pages belonging to LandingFaqResource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListLandingFaqs::route('/'),
            'create' => CreateLandingFaq::route('/create'),
            'edit' => EditLandingFaq::route('/{record}/edit'),
        ];
    }
}

