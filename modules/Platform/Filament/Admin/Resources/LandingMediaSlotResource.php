<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources;

use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Modules\Platform\Filament\Admin\Resources\LandingMediaSlotResource\Pages\EditLandingMediaSlot;
use Modules\Platform\Filament\Admin\Resources\LandingMediaSlotResource\Pages\ListLandingMediaSlots;
use Modules\Platform\Models\LandingMediaSlot;
use UnitEnum;

/**
 * Super Admin resource for uploading and resetting managed public website media slots.
 */
class LandingMediaSlotResource extends Resource
{
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = LandingMediaSlot::class;

    /**
     * Disable tenant scoping on the non-tenant Super Admin panel.
     */
    protected static bool $isScopedToTenant = false;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    /**
     * The navigation label shown in the Super Admin sidebar.
     */
    protected static ?string $navigationLabel = 'Gambar Website & Landing';

    /**
     * The plural model label shown in breadcrumbs and page headers.
     */
    protected static ?string $pluralModelLabel = 'Gambar Website & Landing';

    /**
     * The singular model label.
     */
    protected static ?string $modelLabel = 'Slot Gambar Website';

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Website & CMS';

    /**
     * Sort order inside the Website & CMS navigation group.
     */
    protected static ?int $navigationSort = 2;

    /**
     * Restrict access strictly to Super Admin users.
     */
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && (bool) $user->is_super_admin;
    }

    /**
     * Disable manual creation because system media slots are seeded by key.
     */
    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Prevent deletion of system media slots.
     */
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * Prevent bulk deletion of system media slots.
     */
    public static function canDeleteAny(): bool
    {
        return false;
    }

    /**
     * Define the edit form schema with read-only upload guidance and FileUpload editor.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Panduan Slot Gambar (Read-Only)')
                    ->description('Unggah gambar sesuai ukuran dan rasio yang disarankan agar tampilan website publik tetap tajam dan proporsional.')
                    ->columns(2)
                    ->schema([
                        Placeholder::make('slot_key_info')
                            ->label('Kode Slot')
                            ->content(fn (?LandingMediaSlot $record): string => (string) ($record?->key ?? '-')),
                        Placeholder::make('slot_group_info')
                            ->label('Halaman / Grup')
                            ->content(fn (?LandingMediaSlot $record): string => strtoupper((string) ($record?->page_group ?? '-'))),
                        Placeholder::make('slot_size_info')
                            ->label('Ukuran & Rasio Rekomendasi')
                            ->content(fn (?LandingMediaSlot $record): string => $record
                                ? "{$record->recommended_size} ({$record->aspect_ratio})"
                                : '-'),
                        Placeholder::make('slot_status_info')
                            ->label('Status Saat Ini')
                            ->content(fn (?LandingMediaSlot $record): string => $record?->hasUploadedImage()
                                ? 'Gambar Terunggah'
                                : 'Placeholder Aktif (Belum Ada Gambar)'),
                        Placeholder::make('instruction_id_readonly')
                            ->label('Keterangan Upload (ID)')
                            ->content(fn (?LandingMediaSlot $record): string => (string) ($record?->upload_instruction_id ?? '-'))
                            ->columnSpanFull(),
                        Placeholder::make('instruction_en_readonly')
                            ->label('Upload Instruction (EN)')
                            ->content(fn (?LandingMediaSlot $record): string => (string) ($record?->upload_instruction_en ?? '-'))
                            ->columnSpanFull(),
                    ]),

                Section::make('Upload Gambar & Alt Text SEO')
                    ->columns(2)
                    ->schema([
                        FileUpload::make('image_path')
                            ->label('File Gambar')
                            ->disk('public')
                            ->directory('landing-media')
                            ->image()
                            ->imageEditor()
                            ->maxSize(4096)
                            ->nullable()
                            ->helperText('Format JPG/PNG/WebP, maksimal 4 MB. Kosongkan atau gunakan aksi Reset ke Placeholder untuk kembali ke kotak panduan.')
                            ->columnSpanFull(),
                        TextInput::make('title_id')
                            ->label('Judul Slot (ID)')
                            ->required()
                            ->maxLength(140),
                        TextInput::make('title_en')
                            ->label('Slot Title (EN)')
                            ->required()
                            ->maxLength(140),
                        TextInput::make('alt_text_id')
                            ->label('Alt Text SEO (ID)')
                            ->maxLength(200)
                            ->nullable(),
                        TextInput::make('alt_text_en')
                            ->label('SEO Alt Text (EN)')
                            ->maxLength(200)
                            ->nullable(),
                        Textarea::make('upload_instruction_id')
                            ->label('Catatan Panduan Placeholder (ID)')
                            ->required()
                            ->rows(2),
                        Textarea::make('upload_instruction_en')
                            ->label('Placeholder Guidance Note (EN)')
                            ->required()
                            ->rows(2),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema with thumbnail preview, upload status badges, and Reset action.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                ImageColumn::make('image_path')
                    ->label('Preview')
                    ->disk('public')
                    ->width(72)
                    ->height(48)
                    ->placeholder('Placeholder'),
                TextColumn::make('title_id')
                    ->label('Nama Slot')
                    ->description(fn (LandingMediaSlot $record): string => $record->key)
                    ->searchable(['title_id', 'title_en', 'key'])
                    ->sortable(),
                TextColumn::make('page_group')
                    ->label('Halaman')
                    ->badge()
                    ->color('info')
                    ->sortable(),
                TextColumn::make('recommended_size')
                    ->label('Ukuran Rekomendasi')
                    ->description(fn (LandingMediaSlot $record): string => 'Rasio '.$record->aspect_ratio),
                TextColumn::make('upload_status')
                    ->label('Status')
                    ->badge()
                    ->getStateUsing(fn (LandingMediaSlot $record): string => $record->hasUploadedImage()
                        ? 'Gambar Terunggah'
                        : 'Placeholder Aktif')
                    ->color(fn (string $state): string => $state === 'Gambar Terunggah' ? 'success' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('page_group')
                    ->label('Halaman')
                    ->options([
                        'landing' => 'Landing Page',
                        'features' => 'Fitur',
                        'solutions' => 'Solusi Industri',
                        'about' => 'Tentang Kami',
                    ]),
                TernaryFilter::make('has_image')
                    ->label('Status Upload')
                    ->placeholder('Semua Slot')
                    ->trueLabel('Sudah Diunggah')
                    ->falseLabel('Masih Placeholder')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('image_path')->where('image_path', '!=', ''),
                        false: fn (Builder $query): Builder => $query->where(fn (Builder $q): Builder => $q->whereNull('image_path')->orWhere('image_path', '')),
                    ),
            ])
            ->recordActions([
                EditAction::make()->label('Upload / Edit'),
                Action::make('resetToPlaceholder')
                    ->label('Reset ke Placeholder')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Reset Slot ke Placeholder?')
                    ->modalDescription('File gambar yang sudah diunggah akan dihapus dari penyimpanan dan tampilan website akan kembali menampilkan kotak placeholder panduan.')
                    ->visible(fn (LandingMediaSlot $record): bool => $record->hasUploadedImage())
                    ->action(function (LandingMediaSlot $record): void {
                        $record->resetToPlaceholder();

                        Notification::make()
                            ->title('Slot berhasil dikembalikan ke mode Placeholder.')
                            ->success()
                            ->send();
                    }),
            ]);
    }

    /**
     * Register list and edit pages for LandingMediaSlotResource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListLandingMediaSlots::route('/'),
            'edit' => EditLandingMediaSlot::route('/{record}/edit'),
        ];
    }
}

