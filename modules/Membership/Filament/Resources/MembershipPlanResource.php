<?php

declare(strict_types=1);

namespace Modules\Membership\Filament\Resources;

use App\Concerns\RequiresModule;
use App\Models\Company;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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
use Modules\Core\Models\ProductVariant;
use Modules\Membership\Enums\MembershipPlanType;
use Modules\Membership\Filament\Resources\MembershipPlanResource\Pages\CreateMembershipPlan;
use Modules\Membership\Filament\Resources\MembershipPlanResource\Pages\EditMembershipPlan;
use Modules\Membership\Filament\Resources\MembershipPlanResource\Pages\ListMembershipPlans;
use Modules\Membership\Filament\Support\MembershipLabels;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Support\MembershipUiContext;
use UnitEnum;

/**
 * Tenant-scoped Filament resource for managing gym and membership packages.
 */
class MembershipPlanResource extends Resource
{
    use RequiresModule;

    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = MembershipPlan::class;

    /**
     * Preserve the stable /membership-plans route slug across dynamic industry labels.
     */
    protected static ?string $slug = 'membership-plans';

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    /**
     * The fallback navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Paket Membership';

    /**
     * The fallback navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Membership';

    /**
     * Sort order inside the Membership navigation group.
     */
    protected static ?int $navigationSort = 2;

    /**
     * Return the required module slug controlling access to this resource.
     */
    public static function requiredModuleSlug(): string
    {
        return 'membership';
    }

    /**
     * Resolve the context-aware sidebar navigation group for the active tenant.
     */
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return MembershipUiContext::navigationGroup(self::resolveTenant());
    }

    /**
     * Resolve the context-aware sidebar navigation label for the active tenant.
     */
    public static function getNavigationLabel(): string
    {
        return MembershipUiContext::packageNavigationLabel(self::resolveTenant());
    }

    /**
     * Resolve the context-aware singular model label for the active tenant.
     */
    public static function getModelLabel(): string
    {
        return MembershipUiContext::packageModelLabel(self::resolveTenant());
    }

    /**
     * Resolve the context-aware plural model label for the active tenant.
     */
    public static function getPluralModelLabel(): string
    {
        return MembershipUiContext::packageNavigationLabel(self::resolveTenant());
    }

    /**
     * Define the membership plan create/edit form schema.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(static fn (): string => 'Konfigurasi '.MembershipUiContext::packageModelLabel(self::resolveTenant()))
                    ->columns(2)
                    ->schema([
                        TextInput::make('code')
                            ->label(static fn (): string => MembershipUiContext::isKost(self::resolveTenant()) ? 'Kode Tipe Kamar' : 'Kode Paket')
                            ->required()
                            ->scopedUnique(ignoreRecord: true)
                            ->maxLength(50)
                            ->placeholder(static fn (): string => MembershipUiContext::isKost(self::resolveTenant()) ? 'KOST-AC-30' : 'GYM-MONTHLY-30'),
                        TextInput::make('name')
                            ->label(static fn (): string => 'Nama '.MembershipUiContext::packageModelLabel(self::resolveTenant()))
                            ->required()
                            ->maxLength(150)
                            ->placeholder(static fn (): string => MembershipUiContext::isKost(self::resolveTenant()) ? 'Kamar AC Standar (30 Hari)' : 'Paket Bulanan 30 Hari'),
                        Select::make('plan_type')
                            ->label('Tipe Paket')
                            ->required()
                            ->live()
                            ->default(MembershipPlanType::Duration->value)
                            ->options(MembershipLabels::planTypeOptions())
                            ->hidden(static fn (): bool => MembershipUiContext::isKost(self::resolveTenant()))
                            ->dehydrated(),
                        TextInput::make('price')
                            ->label(static fn (): string => MembershipUiContext::isKost(self::resolveTenant()) ? 'Tarif Sewa' : 'Harga Paket')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->prefix('Rp'),
                        TextInput::make('duration_days')
                            ->label(static fn (): string => MembershipUiContext::isKost(self::resolveTenant()) ? 'Durasi Sewa' : 'Durasi Masa Aktif')
                            ->helperText(static fn (): ?string => MembershipUiContext::isKost(self::resolveTenant()) ? 'Contoh: 30 hari untuk sewa bulanan atau 90 hari untuk triwulan.' : null)
                            ->numeric()
                            ->minValue(1)
                            ->suffix('hari')
                            ->visible(static fn (Get $get): bool => MembershipUiContext::isKost(self::resolveTenant()) || self::requiresDuration($get('plan_type')))
                            ->required(static fn (Get $get): bool => MembershipUiContext::isKost(self::resolveTenant()) || self::requiresDuration($get('plan_type')))
                            ->dehydratedWhenHidden(false),
                        TextInput::make('visit_quota')
                            ->label(static fn (): string => MembershipUiContext::quotaLabel(self::resolveTenant()))
                            ->numeric()
                            ->minValue(1)
                            ->suffix('kali')
                            ->visible(static fn (Get $get): bool => MembershipUiContext::showQuotaColumn(self::resolveTenant()) && self::requiresVisitQuota($get('plan_type')))
                            ->required(static fn (Get $get): bool => MembershipUiContext::showQuotaColumn(self::resolveTenant()) && self::requiresVisitQuota($get('plan_type')))
                            ->dehydratedWhenHidden(false),
                        Select::make('product_variant_id')
                            ->label('Tautan Varian Produk Penjualan (Opsional)')
                            ->searchable()
                            ->preload()
                            ->nullable()
                            ->helperText('Jika ditautkan, pembayaran lunas atas varian produk ini otomatis mengaktifkan atau memperpanjang masa aktif.')
                            ->options(static function (): array {
                                $tenant = Filament::getTenant();

                                if (! $tenant instanceof Company) {
                                    return [];
                                }

                                return ProductVariant::query()
                                    ->with('product')
                                    ->where('company_id', $tenant->getKey())
                                    ->orderBy('sku')
                                    ->get()
                                    ->mapWithKeys(static fn (ProductVariant $variant): array => [
                                        $variant->getKey() => sprintf(
                                            '%s — %s (%s)',
                                            $variant->product?->name ?? 'Produk',
                                            $variant->name,
                                            $variant->sku,
                                        ),
                                    ])
                                    ->all();
                            })
                            ->columnSpanFull(),
                        Toggle::make('allow_freeze')
                            ->label('Izinkan Freeze / Cuti Keanggotaan')
                            ->live()
                            ->default(false)
                            ->visible(static fn (): bool => ! MembershipUiContext::isKost(self::resolveTenant()))
                            ->dehydrated(),
                        TextInput::make('max_freeze_days')
                            ->label('Maksimal Hari Freeze')
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            ->suffix('hari')
                            ->visible(static fn (Get $get): bool => ! MembershipUiContext::isKost(self::resolveTenant()) && (bool) $get('allow_freeze'))
                            ->required(static fn (Get $get): bool => ! MembershipUiContext::isKost(self::resolveTenant()) && (bool) $get('allow_freeze')),
                        Toggle::make('is_active')
                            ->label(static fn (): string => MembershipUiContext::isKost(self::resolveTenant()) ? 'Tipe Kamar Aktif' : 'Paket Aktif')
                            ->default(true),
                        Textarea::make('description')
                            ->label(static fn (): string => MembershipUiContext::isKost(self::resolveTenant()) ? 'Fasilitas & Keterangan Kamar' : 'Deskripsi Manfaat Paket')
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Define the membership plans listing table schema and filters.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('code')
            ->columns([
                TextColumn::make('code')
                    ->label('Kode')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->label(static fn (): string => 'Nama '.MembershipUiContext::packageModelLabel(self::resolveTenant()))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('plan_type')
                    ->label('Tipe')
                    ->badge()
                    ->formatStateUsing(static fn (MembershipPlanType $state): string => MembershipLabels::planTypeLabel($state))
                    ->color(static fn (MembershipPlanType $state): string => MembershipLabels::planTypeColor($state))
                    ->visible(static fn (): bool => ! MembershipUiContext::isKost(self::resolveTenant())),
                TextColumn::make('duration_days')
                    ->label('Durasi')
                    ->suffix(' hari')
                    ->placeholder('-')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('visit_quota')
                    ->label(static fn (): string => MembershipUiContext::quotaLabel(self::resolveTenant()))
                    ->suffix(' kali')
                    ->placeholder('Unlimited')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable()
                    ->visible(static fn (): bool => MembershipUiContext::showQuotaColumn(self::resolveTenant())),
                TextColumn::make('price')
                    ->label(static fn (): string => MembershipUiContext::isKost(self::resolveTenant()) ? 'Tarif' : 'Harga')
                    ->money('IDR')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                IconColumn::make('allow_freeze')
                    ->label('Freeze')
                    ->boolean()
                    ->visible(static fn (): bool => ! MembershipUiContext::isKost(self::resolveTenant())),
                TextColumn::make('productVariant.sku')
                    ->label('SKU Produk')
                    ->badge()
                    ->placeholder('-')
                    ->toggleable(),
                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('plan_type')
                    ->label('Tipe Paket')
                    ->options(MembershipLabels::planTypeOptions())
                    ->visible(static fn (): bool => ! MembershipUiContext::isKost(self::resolveTenant())),
                TernaryFilter::make('allow_freeze')
                    ->label('Izinkan Freeze')
                    ->visible(static fn (): bool => ! MembershipUiContext::isKost(self::resolveTenant())),
                TernaryFilter::make('is_active')
                    ->label('Status Aktif'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->visible(static fn (MembershipPlan $record): bool => ! $record->subscriptions()->exists()),
            ]);
    }

    /**
     * Register the pages belonging to this resource.
     *
     * @return array<string, \Filament\Resources\Pages\PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListMembershipPlans::route('/'),
            'create' => CreateMembershipPlan::route('/create'),
            'edit' => EditMembershipPlan::route('/{record}/edit'),
        ];
    }

    /**
     * Determine whether the selected plan type requires a calendar duration in days.
     */
    private static function requiresDuration(mixed $planType): bool
    {
        $value = $planType instanceof MembershipPlanType ? $planType->value : (string) $planType;

        return in_array($value, [MembershipPlanType::Duration->value, MembershipPlanType::Hybrid->value], true);
    }

    /**
     * Resolve the active Filament tenant company safely when rendering UI components.
     */
    private static function resolveTenant(): ?Company
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company ? $tenant : null;
    }

    /**
     * Determine whether the selected plan type requires a finite visit quota.
     */
    private static function requiresVisitQuota(mixed $planType): bool
    {
        $value = $planType instanceof MembershipPlanType ? $planType->value : (string) $planType;

        return in_array($value, [MembershipPlanType::VisitQuota->value, MembershipPlanType::Hybrid->value], true);
    }
}

