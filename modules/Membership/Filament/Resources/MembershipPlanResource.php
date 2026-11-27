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
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Paket Membership';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Membership & Gym';

    /**
     * Sort order inside the Membership & Gym navigation group.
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
     * Define the membership plan create/edit form schema.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Konfigurasi Paket Membership')
                    ->columns(2)
                    ->schema([
                        TextInput::make('code')
                            ->label('Kode Paket')
                            ->required()
                            ->scopedUnique(ignoreRecord: true)
                            ->maxLength(50)
                            ->placeholder('GYM-MONTHLY-30'),
                        TextInput::make('name')
                            ->label('Nama Paket')
                            ->required()
                            ->maxLength(150)
                            ->placeholder('Paket Bulanan 30 Hari'),
                        Select::make('plan_type')
                            ->label('Tipe Paket')
                            ->required()
                            ->live()
                            ->default(MembershipPlanType::Duration->value)
                            ->options(MembershipLabels::planTypeOptions()),
                        TextInput::make('price')
                            ->label('Harga Paket')
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->prefix('Rp'),
                        TextInput::make('duration_days')
                            ->label('Durasi Masa Aktif')
                            ->numeric()
                            ->minValue(1)
                            ->suffix('hari')
                            ->visible(static fn (Get $get): bool => self::requiresDuration($get('plan_type')))
                            ->required(static fn (Get $get): bool => self::requiresDuration($get('plan_type')))
                            ->dehydratedWhenHidden(false),
                        TextInput::make('visit_quota')
                            ->label('Kuota Kunjungan')
                            ->numeric()
                            ->minValue(1)
                            ->suffix('kali')
                            ->visible(static fn (Get $get): bool => self::requiresVisitQuota($get('plan_type')))
                            ->required(static fn (Get $get): bool => self::requiresVisitQuota($get('plan_type')))
                            ->dehydratedWhenHidden(false),
                        Select::make('product_variant_id')
                            ->label('Tautan Varian Produk Penjualan (Opsional)')
                            ->searchable()
                            ->preload()
                            ->nullable()
                            ->helperText('Jika ditautkan, pembayaran lunas atas varian produk ini otomatis mengaktifkan atau memperpanjang membership.')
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
                            ->default(false),
                        TextInput::make('max_freeze_days')
                            ->label('Maksimal Hari Freeze')
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            ->suffix('hari')
                            ->visible(static fn (Get $get): bool => (bool) $get('allow_freeze'))
                            ->required(static fn (Get $get): bool => (bool) $get('allow_freeze')),
                        Toggle::make('is_active')
                            ->label('Paket Aktif')
                            ->default(true),
                        Textarea::make('description')
                            ->label('Deskripsi Manfaat Paket')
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
                    ->label('Nama Paket')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('plan_type')
                    ->label('Tipe')
                    ->badge()
                    ->formatStateUsing(static fn (MembershipPlanType $state): string => MembershipLabels::planTypeLabel($state))
                    ->color(static fn (MembershipPlanType $state): string => MembershipLabels::planTypeColor($state)),
                TextColumn::make('duration_days')
                    ->label('Durasi')
                    ->suffix(' hari')
                    ->placeholder('-')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('visit_quota')
                    ->label('Kuota')
                    ->suffix(' kali')
                    ->placeholder('Unlimited')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                TextColumn::make('price')
                    ->label('Harga')
                    ->money('IDR')
                    ->alignEnd()
                    ->extraAttributes(['class' => 'tabular-nums'])
                    ->sortable(),
                IconColumn::make('allow_freeze')
                    ->label('Freeze')
                    ->boolean(),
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
                    ->options(MembershipLabels::planTypeOptions()),
                TernaryFilter::make('allow_freeze')
                    ->label('Izinkan Freeze'),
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
     * Determine whether the selected plan type requires a finite visit quota.
     */
    private static function requiresVisitQuota(mixed $planType): bool
    {
        $value = $planType instanceof MembershipPlanType ? $planType->value : (string) $planType;

        return in_array($value, [MembershipPlanType::VisitQuota->value, MembershipPlanType::Hybrid->value], true);
    }
}

