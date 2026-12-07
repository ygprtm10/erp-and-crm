<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources;

use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Modules\Platform\Enums\PromoApplicableTarget;
use Modules\Platform\Enums\PromoDiscountType;
use Modules\Platform\Filament\Admin\Resources\SaasPromoCodeResource\Pages\CreateSaasPromoCode;
use Modules\Platform\Filament\Admin\Resources\SaasPromoCodeResource\Pages\EditSaasPromoCode;
use Modules\Platform\Filament\Admin\Resources\SaasPromoCodeResource\Pages\ListSaasPromoCodes;
use Modules\Platform\Filament\Admin\Resources\SaasPromoCodeResource\RelationManagers\RedemptionsRelationManager;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasPromoCode;
use Modules\Platform\Services\SaasCatalogPricingService;
use UnitEnum;

/**
 * Super Admin resource for managing SaaS subscription promo codes (vouchers) and redemption tracking.
 */
class SaasPromoCodeResource extends Resource
{
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = SaasPromoCode::class;

    /**
     * Disable tenant scoping on the non-tenant Super Admin panel.
     */
    protected static bool $isScopedToTenant = false;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Katalog & Promo';

    /**
     * The Indonesian navigation label shown in /backoffice.
     */
    protected static ?string $navigationLabel = 'Kode Promo';

    /**
     * The singular model label.
     */
    protected static ?string $modelLabel = 'Kode Promo';

    /**
     * The plural model label.
     */
    protected static ?string $pluralModelLabel = 'Kode Promo';

    /**
     * Sort order inside Katalog & Promo.
     */
    protected static ?int $navigationSort = 3;

    /**
     * Define the create/edit form schema for SaasPromoCode records.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Identitas Kode Promo')
                    ->columns(2)
                    ->schema([
                        TextInput::make('code')
                            ->label('Kode Promo')
                            ->required()
                            ->maxLength(40)
                            ->unique(ignoreRecord: true)
                            ->extraInputAttributes(['class' => 'uppercase font-mono'])
                            ->helperText('Otomatis disimpan dalam huruf kapital (contoh: HEMAT20).'),
                        TextInput::make('name')
                            ->label('Nama Program Promo')
                            ->required()
                            ->maxLength(120),
                        TextInput::make('description_id')
                            ->label('Keterangan Singkat (ID)')
                            ->maxLength(255)
                            ->nullable(),
                        TextInput::make('description_en')
                            ->label('Short Description (EN)')
                            ->maxLength(255)
                            ->nullable(),
                    ]),

                Section::make('Skema Diskon & Batas Transaksi')
                    ->columns(2)
                    ->schema([
                        Select::make('discount_type')
                            ->label('Tipe Diskon')
                            ->options(PromoDiscountType::options())
                            ->default(PromoDiscountType::Percentage->value)
                            ->live()
                            ->required(),
                        TextInput::make('discount_value')
                            ->label('Nilai Diskon')
                            ->required()
                            ->numeric()
                            ->minValue(0.01)
                            ->suffix(static fn (Get $get): ?string => $get('discount_type') === PromoDiscountType::Percentage->value ? '%' : null)
                            ->prefix(static fn (Get $get): ?string => $get('discount_type') === PromoDiscountType::Fixed->value ? 'Rp' : null),
                        TextInput::make('max_discount_amount')
                            ->label('Maksimal Potongan (Opsional)')
                            ->numeric()
                            ->minValue(0)
                            ->nullable()
                            ->prefix('Rp')
                            ->visible(static fn (Get $get): bool => $get('discount_type') === PromoDiscountType::Percentage->value)
                            ->helperText('Batas maksimal diskon dalam Rupiah untuk tipe persentase.'),
                        TextInput::make('min_transaction_amount')
                            ->label('Minimal Transaksi')
                            ->numeric()
                            ->minValue(0)
                            ->default('0.0000')
                            ->prefix('Rp')
                            ->required(),
                    ]),

                Section::make('Target Paket, Siklus & Kuota')
                    ->columns(2)
                    ->schema([
                        Select::make('applicable_target')
                            ->label('Berlaku Untuk')
                            ->options(PromoApplicableTarget::options())
                            ->default(PromoApplicableTarget::All->value)
                            ->live()
                            ->required(),
                        CheckboxList::make('applicable_cycles')
                            ->label('Siklus Pembayaran (Kosongkan = Semua)')
                            ->options([
                                'monthly' => 'Bulanan',
                                'yearly' => 'Tahunan',
                            ])
                            ->columns(2),
                        Select::make('applicable_bundle_ids')
                            ->label('Khusus Paket Tertentu (Opsional)')
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->options(static fn (): array => SaasBundle::query()
                                ->orderBy('sort_order')
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->visible(static fn (Get $get): bool => $get('applicable_target') !== PromoApplicableTarget::Module->value)
                            ->columnSpanFull(),
                        TextInput::make('max_total_uses')
                            ->label('Kuota Total (Kosongkan = Tanpa Batas)')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->nullable(),
                        TextInput::make('max_uses_per_company')
                            ->label('Batas Pemakaian per Perusahaan')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->default(1)
                            ->required(),
                        DateTimePicker::make('starts_at')
                            ->label('Mulai Berlaku')
                            ->native(false)
                            ->seconds(false)
                            ->nullable(),
                        DateTimePicker::make('ends_at')
                            ->label('Berakhir Pada')
                            ->native(false)
                            ->seconds(false)
                            ->nullable(),
                        Toggle::make('is_active')
                            ->label('Kode Promo Aktif')
                            ->default(true),
                        Toggle::make('show_banner_on_pricing')
                            ->label('Tampilkan di Announcement Bar Website')
                            ->helperText('Menampilkan kode promo ini di pita pengumuman bagian paling atas website publik (di atas navigasi).')
                            ->default(false),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema for SaasPromoCode records.
     */
    public static function table(Table $table): Table
    {
        $pricingService = app(SaasCatalogPricingService::class);

        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('code')
                    ->label('Kode')
                    ->fontFamily('mono')
                    ->weight('bold')
                    ->copyable()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->label('Program Promo')
                    ->searchable(),
                TextColumn::make('discount_display')
                    ->label('Diskon')
                    ->badge()
                    ->color('success')
                    ->state(static function (SaasPromoCode $record) use ($pricingService): string {
                        if ($record->discount_type === PromoDiscountType::Percentage) {
                            $pct = rtrim(rtrim((string) $record->discount_value, '0'), '.');
                            $maxLabel = $record->max_discount_amount !== null
                                ? ' (maks. '.$pricingService->formatRupiah((string) $record->max_discount_amount).')'
                                : '';

                            return "{$pct}%{$maxLabel}";
                        }

                        return $pricingService->formatRupiah((string) $record->discount_value);
                    }),
                TextColumn::make('applicable_target')
                    ->label('Target')
                    ->badge()
                    ->color('info')
                    ->formatStateUsing(static fn (PromoApplicableTarget $state): string => $state->label()),
                TextColumn::make('quota_usage')
                    ->label('Terpakai / Kuota')
                    ->extraCellAttributes(['class' => 'tabular-nums'])
                    ->state(static fn (SaasPromoCode $record): string => $record->max_total_uses !== null
                        ? "{$record->used_count} / {$record->max_total_uses}"
                        : "{$record->used_count} / ∞"),
                TextColumn::make('ends_at')
                    ->label('Berlaku s/d')
                    ->dateTime('d M Y H:i')
                    ->placeholder('Tanpa Batas')
                    ->sortable(),
                IconColumn::make('show_banner_on_pricing')
                    ->label('Announcement Bar')
                    ->boolean(),
                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Status Aktif'),
                SelectFilter::make('discount_type')
                    ->label('Tipe Diskon')
                    ->options(PromoDiscountType::options()),
                TernaryFilter::make('show_banner_on_pricing')
                    ->label('Tampil di Announcement Bar'),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * Register the redemptions relation manager on EditSaasPromoCode.
     *
     * @return array<int, class-string>
     */
    public static function getRelations(): array
    {
        return [
            RedemptionsRelationManager::class,
        ];
    }

    /**
     * Register pages belonging to the SaasPromoCode resource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListSaasPromoCodes::route('/'),
            'create' => CreateSaasPromoCode::route('/create'),
            'edit' => EditSaasPromoCode::route('/{record}/edit'),
        ];
    }
}
