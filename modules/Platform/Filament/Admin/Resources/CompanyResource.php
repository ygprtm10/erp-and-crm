<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources;

use App\Models\Company;
use App\Models\User;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Filament\Admin\Resources\CompanyResource\Pages\CreateCompany;
use Modules\Platform\Filament\Admin\Resources\CompanyResource\Pages\EditCompany;
use Modules\Platform\Filament\Admin\Resources\CompanyResource\Pages\ListCompanies;
use Modules\Platform\Filament\Admin\Resources\CompanyResource\Pages\ViewCompany;
use Modules\Platform\Filament\Admin\Resources\CompanyResource\RelationManagers\CompanyModulesRelationManager;
use Modules\Platform\Filament\Admin\Resources\CompanyResource\RelationManagers\SubscriptionInvoicesRelationManager;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasSubscription;
use Modules\Platform\Services\CompanyModuleManagementService;
use Modules\Platform\Services\CompanyProvisioningService;
use Modules\Platform\Services\PlatformAuditLogService;
use Modules\Platform\Services\SaasCatalogPricingService;
use Modules\Platform\Services\SaasRevenueAnalyticsService;
use UnitEnum;

/**
 * Super Admin resource for managing multi-tenant Company records and module entitlements.
 */
class CompanyResource extends Resource
{
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = Company::class;

    /**
     * Disable tenant scoping on the non-tenant Super Admin panel.
     */
    protected static bool $isScopedToTenant = false;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Pelanggan & Pendapatan';

    /**
     * The Indonesian navigation label shown in /backoffice.
     */
    protected static ?string $navigationLabel = 'Perusahaan & Tenant';

    /**
     * The singular model label.
     */
    protected static ?string $modelLabel = 'Perusahaan';

    /**
     * The plural model label.
     */
    protected static ?string $pluralModelLabel = 'Perusahaan & Tenant';

    /**
     * Sort order inside Pelanggan & Pendapatan.
     */
    protected static ?int $navigationSort = 2;

    /**
     * Eager-load company module entitlements, owners, and paid subscriptions to prevent N+1 queries in ListCompanies.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with([
                'companyModules' => static fn ($query) => $query
                    ->withoutGlobalScope('company')
                    ->with('module'),
                'users' => static fn ($query) => $query->wherePivot('is_owner', true),
                'subscriptions' => static fn ($query) => $query
                    ->withoutGlobalScope('company')
                    ->where('status', SubscriptionStatus::Paid->value),
            ]);
    }

    /**
     * Define the create/edit form schema for Company records.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Company Identity')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('slug')
                            ->required()
                            ->alphaDash()
                            ->unique(ignoreRecord: true)
                            ->maxLength(255),
                        TextInput::make('custom_domain')
                            ->nullable()
                            ->unique(ignoreRecord: true)
                            ->maxLength(255),
                        Toggle::make('is_active')
                            ->default(true)
                            ->required(),
                    ]),
            ]);
    }

    /**
     * Define the read-only detail infolist schema displayed on ViewCompany.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Company Overview')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('name')
                            ->label('Nama Perusahaan'),
                        TextEntry::make('slug')
                            ->badge()
                            ->copyable(),
                        TextEntry::make('custom_domain')
                            ->label('Custom Domain')
                            ->placeholder('-'),
                        IconEntry::make('is_active')
                            ->label('Status Tenant')
                            ->boolean(),
                        TextEntry::make('subscription_status')
                            ->label('Status Langganan / Trial')
                            ->badge()
                            ->state(static fn (Company $record): string => $record->subscriptionStatusLabel())
                            ->color(static fn (Company $record): string => $record->subscriptionStatusColor()),
                        TextEntry::make('current_plan_label')
                            ->label('Paket Aktif')
                            ->badge()
                            ->color('primary')
                            ->state(static fn (Company $record): string => app(SaasRevenueAnalyticsService::class)->resolveCompanyPlanLabel($record)),
                        TextEntry::make('owner_display')
                            ->label('Pemilik (Owner)')
                            ->state(static fn (Company $record): string => static::resolveOwnerLabel($record)),
                        TextEntry::make('lifetime_value')
                            ->label('Total Pembayaran (LTV)')
                            ->weight('bold')
                            ->state(static fn (Company $record): string => static::calculateCompanyLtvFormatted($record)),
                        TextEntry::make('created_at')
                            ->label('Tanggal Daftar')
                            ->dateTime('d M Y H:i'),
                        TextEntry::make('active_modules_summary')
                            ->label('Modul Aktif')
                            ->badge()
                            ->state(static fn (Company $record): array => static::resolveActiveModuleNames($record))
                            ->placeholder('Tidak ada modul aktif')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema for Company records.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Perusahaan')
                    ->description(static fn (Company $record): string => static::resolveOwnerLabel($record))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('slug')
                    ->label('Slug')
                    ->searchable()
                    ->copyable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('current_plan')
                    ->label('Paket Aktif')
                    ->badge()
                    ->color('primary')
                    ->state(static fn (Company $record): string => app(SaasRevenueAnalyticsService::class)->resolveCompanyPlanLabel($record)),
                TextColumn::make('subscription_status')
                    ->label('Status Langganan / Trial')
                    ->badge()
                    ->state(static fn (Company $record): string => $record->subscriptionStatusLabel())
                    ->color(static fn (Company $record): string => $record->subscriptionStatusColor()),
                TextColumn::make('lifetime_value')
                    ->label('Total Bayar (LTV)')
                    ->alignEnd()
                    ->extraCellAttributes(['class' => 'tabular-nums font-semibold'])
                    ->state(static fn (Company $record): string => static::calculateCompanyLtvFormatted($record)),
                TextColumn::make('active_modules')
                    ->label('Modul Aktif')
                    ->badge()
                    ->state(static fn (Company $record): array => static::resolveActiveModuleNames($record))
                    ->limitList(4)
                    ->expandableLimitedList()
                    ->placeholder('Tidak ada modul aktif'),
                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Tanggal Daftar')
                    ->dateTime('d M Y')
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Active Status'),
                SelectFilter::make('active_module')
                    ->label('Modul Aktif')
                    ->searchable()
                    ->preload()
                    ->options(static fn (): array => SaasModule::query()
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->query(static function (Builder $query, array $data): Builder {
                        $moduleId = $data['value'] ?? null;

                        if (! filled($moduleId)) {
                            return $query;
                        }

                        $now = now();

                        return $query->whereHas('companyModules', static function (Builder $subQuery) use ($moduleId, $now): void {
                            $subQuery->withoutGlobalScope('company')
                                ->where('module_id', (int) $moduleId)
                                ->whereIn('status', [
                                    CompanyModuleStatus::Active->value,
                                    CompanyModuleStatus::Trial->value,
                                ])
                                ->where(static function (Builder $expiryQuery) use ($now): void {
                                    $expiryQuery->whereNull('expires_at')
                                        ->orWhere('expires_at', '>', $now);
                                });
                        });
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                    static::makeManageModulesAction(),
                    static::makeApplyBundleAction(),
                    static::makeExtendTrialAction(),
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
     * Build the reusable "Atur Modul" modal action for table rows and record headers.
     */
    public static function makeManageModulesAction(): Action
    {
        return Action::make('manageModules')
            ->label('Atur Modul')
            ->icon(Heroicon::OutlinedSquares2x2)
            ->color('primary')
            ->modalWidth('2xl')
            ->modalHeading(static fn (Company $record): string => "Atur Modul — {$record->name}")
            ->modalSubmitActionLabel('Simpan Modul')
            ->fillForm(static function (Company $record): array {
                $service = app(CompanyModuleManagementService::class);
                $activeIds = $service->resolveActiveModuleIds($record);
                $defaults = static::resolveExpiryFormDefaults($record);

                return [
                    'module_ids' => $activeIds,
                    'is_lifetime' => $defaults['is_lifetime'],
                    'expires_at' => $defaults['expires_at'],
                    'notes' => null,
                ];
            })
            ->schema([
                CheckboxList::make('module_ids')
                    ->label('Daftar Modul SaaS')
                    ->options(static fn (): array => SaasModule::query()
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->descriptions(static fn (): array => static::buildModuleDescriptions())
                    ->columns(2)
                    ->searchable()
                    ->bulkToggleable(),
                Toggle::make('is_lifetime')
                    ->label('Aktif Tanpa Batas Waktu')
                    ->live(),
                DateTimePicker::make('expires_at')
                    ->label('Tanggal Kedaluwarsa')
                    ->native(false)
                    ->seconds(false)
                    ->default(static fn () => now()->addDays(30))
                    ->visible(static fn (Get $get): bool => ! (bool) $get('is_lifetime'))
                    ->required(static fn (Get $get): bool => ! (bool) $get('is_lifetime')),
                Textarea::make('notes')
                    ->label('Catatan Admin (Opsional)')
                    ->rows(2)
                    ->maxLength(500)
                    ->placeholder('Contoh: Aktivasi manual klien VIP'),
            ])
            ->action(static function (Company $record, array $data): void {
                $expiresAt = (bool) ($data['is_lifetime'] ?? false)
                    ? null
                    : Carbon::parse((string) $data['expires_at']);

                /** @var User|null $actor */
                $actor = Auth::user();

                app(CompanyModuleManagementService::class)->syncCompanyModules(
                    company: $record,
                    moduleIds: is_array($data['module_ids'] ?? null) ? $data['module_ids'] : [],
                    expiresAt: $expiresAt,
                    actor: $actor,
                    notes: isset($data['notes']) ? (string) $data['notes'] : null,
                );

                app(PlatformAuditLogService::class)->record(
                    action: 'company.modules_updated',
                    summary: "Mengatur modul manual untuk perusahaan {$record->name}",
                    subject: $record,
                    metadata: [
                        'module_ids' => is_array($data['module_ids'] ?? null) ? $data['module_ids'] : [],
                        'is_lifetime' => (bool) ($data['is_lifetime'] ?? false),
                    ],
                    actor: $actor,
                );

                Notification::make()
                    ->title('Hak akses modul diperbarui.')
                    ->body("Pengaturan modul untuk {$record->name} telah disimpan dan langsung berlaku.")
                    ->success()
                    ->send();
            });
    }

    /**
     * Build the reusable "Terapkan Paket" modal action for table rows, record headers, and relation managers.
     */
    public static function makeApplyBundleAction(?Closure $companyResolver = null): Action
    {
        $resolveCompany = $companyResolver ?? static fn (Company $record): Company => $record;

        return Action::make('applyBundle')
            ->label('Terapkan Paket')
            ->icon(Heroicon::OutlinedArchiveBox)
            ->color('info')
            ->modalWidth('xl')
            ->modalHeading(static function (mixed $record, mixed $livewire) use ($resolveCompany): string {
                $company = $record instanceof Company ? $record : $resolveCompany($livewire);

                return "Terapkan Paket — {$company->name}";
            })
            ->modalSubmitActionLabel('Terapkan Paket')
            ->schema([
                Select::make('bundle_id')
                    ->label('Pilih Paket (Bundle)')
                    ->options(static fn (): array => SaasBundle::query()
                        ->where('is_active', true)
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->searchable()
                    ->preload()
                    ->live()
                    ->required(),
                Placeholder::make('bundle_modules_preview')
                    ->label('Modul di Dalam Paket Terpilih')
                    ->content(static function (Get $get): string {
                        $bundleId = $get('bundle_id');

                        if (! filled($bundleId)) {
                            return 'Pilih paket terlebih dahulu untuk melihat daftar modul yang akan diaktifkan.';
                        }

                        $bundle = SaasBundle::query()->find((int) $bundleId);

                        if (! $bundle instanceof SaasBundle) {
                            return 'Paket tidak ditemukan.';
                        }

                        $moduleIds = is_array($bundle->module_ids) ? $bundle->module_ids : [];
                        $moduleNames = SaasModule::query()
                            ->whereIn('id', $moduleIds)
                            ->orderBy('name')
                            ->pluck('name')
                            ->all();

                        return $moduleNames !== []
                            ? implode(', ', $moduleNames)
                            : 'Paket ini belum memiliki daftar modul.';
                    }),
                Radio::make('mode')
                    ->label('Mode Penerapan Paket')
                    ->options([
                        'merge' => 'Tambahkan ke Modul Saat Ini',
                        'replace' => 'Ganti Sesuai Isi Paket',
                    ])
                    ->descriptions([
                        'merge' => 'Aktifkan seluruh modul di dalam paket tanpa mencabut modul lain yang sudah dimiliki.',
                        'replace' => 'Aktifkan hanya modul di dalam paket dan nonaktifkan seluruh modul lain di luar paket.',
                    ])
                    ->default('merge')
                    ->required(),
                Toggle::make('is_lifetime')
                    ->label('Aktif Tanpa Batas Waktu')
                    ->live()
                    ->default(false),
                DateTimePicker::make('expires_at')
                    ->label('Tanggal Kedaluwarsa')
                    ->native(false)
                    ->seconds(false)
                    ->default(static fn () => now()->addDays(30))
                    ->visible(static fn (Get $get): bool => ! (bool) $get('is_lifetime'))
                    ->required(static fn (Get $get): bool => ! (bool) $get('is_lifetime')),
                Textarea::make('notes')
                    ->label('Catatan Admin (Opsional)')
                    ->rows(2)
                    ->maxLength(500)
                    ->placeholder('Contoh: Paket promo onboarding tahunan'),
            ])
            ->action(static function (mixed $record, mixed $livewire, array $data) use ($resolveCompany): void {
                /** @var Company $company */
                $company = $record instanceof Company ? $record : $resolveCompany($livewire);
                $bundle = SaasBundle::query()->findOrFail((int) $data['bundle_id']);
                $expiresAt = (bool) ($data['is_lifetime'] ?? false)
                    ? null
                    : Carbon::parse((string) $data['expires_at']);

                /** @var User|null $actor */
                $actor = Auth::user();

                $summary = app(CompanyModuleManagementService::class)->applyBundleToCompany(
                    company: $company,
                    bundle: $bundle,
                    mode: (string) ($data['mode'] ?? 'merge'),
                    expiresAt: $expiresAt,
                    actor: $actor,
                    notes: isset($data['notes']) ? (string) $data['notes'] : null,
                );

                app(PlatformAuditLogService::class)->record(
                    action: 'company.bundle_applied',
                    summary: "Menerapkan paket {$bundle->name} pada perusahaan {$company->name}",
                    subject: $company,
                    metadata: [
                        'bundle_id' => $bundle->getKey(),
                        'mode' => (string) ($data['mode'] ?? 'merge'),
                        'activated_count' => $summary['activated_count'],
                        'revoked_count' => $summary['revoked_count'],
                    ],
                    actor: $actor,
                );

                $moduleList = implode(', ', $summary['module_names']);

                Notification::make()
                    ->title("Paket {$bundle->name} diterapkan.")
                    ->body("Diaktifkan: {$summary['activated_count']} modul ({$moduleList}). Dicabut: {$summary['revoked_count']} modul.")
                    ->success()
                    ->send();
            });
    }

    /**
     * Build the "Perpanjang Trial" modal action enabling Super Admins to extend a company's trial window.
     */
    public static function makeExtendTrialAction(): Action
    {
        return Action::make('extendTrial')
            ->label('Perpanjang Trial')
            ->icon(Heroicon::OutlinedClock)
            ->color('warning')
            ->modalWidth('md')
            ->modalHeading(static fn (Company $record): string => "Perpanjang Trial — {$record->name}")
            ->modalDescription('Tambahkan durasi masa percobaan gratis dan aktifkan kembali modul trial perusahaan ini.')
            ->modalSubmitActionLabel('Perpanjang Trial')
            ->schema([
                Select::make('extra_days')
                    ->label('Durasi Perpanjangan')
                    ->options([
                        7 => '+7 Hari',
                        14 => '+14 Hari',
                        30 => '+30 Hari',
                    ])
                    ->default(14)
                    ->required(),
            ])
            ->action(static function (Company $record, array $data): void {
                /** @var User|null $actor */
                $actor = Auth::user();

                if (! $actor instanceof User) {
                    return;
                }

                $extraDays = (int) ($data['extra_days'] ?? 14);

                app(CompanyProvisioningService::class)->extendTrial(
                    company: $record,
                    superAdmin: $actor,
                    extraDays: $extraDays,
                );

                app(PlatformAuditLogService::class)->record(
                    action: 'company.trial_extended',
                    summary: "Memperpanjang masa trial {$record->name} selama +{$extraDays} hari",
                    subject: $record,
                    metadata: [
                        'extra_days' => $extraDays,
                    ],
                    actor: $actor,
                );

                $record->refresh();
                $untilLabel = $record->trial_ends_at?->format('d M Y H:i') ?? '-';

                Notification::make()
                    ->title("Trial diperpanjang +{$extraDays} hari.")
                    ->body("Masa trial {$record->name} kini aktif hingga {$untilLabel}.")
                    ->success()
                    ->send();
            });
    }

    /**
     * Register relation managers displayed on ViewCompany and EditCompany.
     *
     * @return array<int, class-string>
     */
    public static function getRelations(): array
    {
        return [
            CompanyModulesRelationManager::class,
            SubscriptionInvoicesRelationManager::class,
        ];
    }

    /**
     * Register pages belonging to the Company resource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListCompanies::route('/'),
            'create' => CreateCompany::route('/create'),
            'view' => ViewCompany::route('/{record}'),
            'edit' => EditCompany::route('/{record}/edit'),
        ];
    }

    /**
     * Resolve the display label for the primary Owner of a Company.
     */
    private static function resolveOwnerLabel(Company $company): string
    {
        $owner = $company->relationLoaded('users')
            ? $company->users->first()
            : $company->users()->wherePivot('is_owner', true)->first();

        if (! $owner instanceof User) {
            return '-';
        }

        return "{$owner->name} ({$owner->email})";
    }

    /**
     * Calculate total paid SaaS subscription Lifetime Value (LTV) for a Company strictly via bcmath.
     */
    private static function calculateCompanyLtvFormatted(Company $company): string
    {
        $subscriptions = $company->relationLoaded('subscriptions')
            ? $company->subscriptions
            : $company->subscriptions()
                ->withoutGlobalScope('company')
                ->where('status', SubscriptionStatus::Paid->value)
                ->get(['amount']);

        $total = '0.0000';
        foreach ($subscriptions as $subscription) {
            if ($subscription instanceof SaasSubscription) {
                $total = bcadd($total, bcadd((string) $subscription->amount, '0', 4), 4);
            }
        }

        return app(SaasCatalogPricingService::class)->formatRupiah($total);
    }

    /**
     * Resolve sorted active module display names from the company's eager-loaded entitlements.
     *
     * @return list<string>
     */
    private static function resolveActiveModuleNames(Company $company): array
    {
        $entitlements = $company->relationLoaded('companyModules')
            ? $company->companyModules
            : $company->companyModules()->withoutGlobalScope('company')->with('module')->get();

        return $entitlements
            ->filter(static fn (CompanyModule $entitlement): bool => $entitlement->isCurrentlyActive() && $entitlement->module instanceof SaasModule)
            ->map(static fn (CompanyModule $entitlement): string => $entitlement->module->name)
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Build concise descriptions for each SaaS module displayed inside CheckboxList.
     *
     * @return array<int, string>
     */
    private static function buildModuleDescriptions(): array
    {
        return SaasModule::query()
            ->orderBy('name')
            ->get()
            ->mapWithKeys(static function (SaasModule $module): array {
                $required = is_array($module->required_modules) ? $module->required_modules : [];
                $priceLabel = 'Rp '.number_format((float) $module->monthly_price, 0, ',', '.').'/bln';
                $description = "Slug: {$module->slug} • {$priceLabel}";

                if ($required !== []) {
                    $description .= ' • Butuh: '.implode(', ', $required);
                }

                return [$module->getKey() => $description];
            })
            ->all();
    }

    /**
     * Derive default lifetime toggle and expiration timestamp from existing active entitlements.
     *
     * @return array{is_lifetime: bool, expires_at: Carbon}
     */
    private static function resolveExpiryFormDefaults(Company $company): array
    {
        $activeEntitlements = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->get()
            ->filter(static fn (CompanyModule $entitlement): bool => $entitlement->isCurrentlyActive());

        if ($activeEntitlements->isEmpty()) {
            return [
                'is_lifetime' => false,
                'expires_at' => now()->addDays(30),
            ];
        }

        $hasOnlyLifetime = $activeEntitlements->every(
            static fn (CompanyModule $entitlement): bool => $entitlement->expires_at === null,
        );

        if ($hasOnlyLifetime) {
            return [
                'is_lifetime' => true,
                'expires_at' => now()->addDays(30),
            ];
        }

        $latestExpiry = $activeEntitlements
            ->pluck('expires_at')
            ->filter()
            ->sortDesc()
            ->first();

        return [
            'is_lifetime' => false,
            'expires_at' => $latestExpiry instanceof Carbon ? $latestExpiry : now()->addDays(30),
        ];
    }
}
