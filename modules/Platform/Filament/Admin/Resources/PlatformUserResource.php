<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources;

use App\Models\Company;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Modules\Platform\Enums\CompanyRole;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Filament\Admin\Resources\PlatformUserResource\Pages\ListPlatformUsers;
use Modules\Platform\Filament\Admin\Resources\PlatformUserResource\Pages\ViewPlatformUser;
use Modules\Platform\Models\SaasSubscription;
use Modules\Platform\Services\PlatformAuditLogService;
use Modules\Platform\Services\SaasCatalogPricingService;
use Modules\Platform\Services\SaasRevenueAnalyticsService;
use UnitEnum;

/**
 * Super Admin resource for inspecting registered tenant users, their companies/plans, and manual email verification.
 */
class PlatformUserResource extends Resource
{
    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = User::class;

    /**
     * Explicit URL slug for /backoffice/platform-users.
     */
    protected static ?string $slug = 'platform-users';

    /**
     * Disable tenant scoping on the non-tenant Super Admin panel.
     */
    protected static bool $isScopedToTenant = false;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    /**
     * The navigation group in the Super Admin sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Pelanggan & Pendapatan';

    /**
     * The Indonesian navigation label shown in /backoffice.
     */
    protected static ?string $navigationLabel = 'Riwayat Pengguna';

    /**
     * The singular model label.
     */
    protected static ?string $modelLabel = 'Pengguna';

    /**
     * The plural model label.
     */
    protected static ?string $pluralModelLabel = 'Riwayat Pengguna';

    /**
     * Sort order inside Pelanggan & Pendapatan.
     */
    protected static ?int $navigationSort = 1;

    /**
     * Disallow manual user creation from this read-mostly onboarding history view.
     */
    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Default query shows registered non-super-admin users with eager-loaded companies and module entitlements.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('is_super_admin', false)
            ->with([
                'companies.companyModules' => static fn ($query) => $query
                    ->withoutGlobalScope('company')
                    ->with('module'),
            ]);
    }

    /**
     * Define the detailed infolist displayed on ViewPlatformUser.
     */
    public static function infolist(Schema $schema): Schema
    {
        $analyticsService = app(SaasRevenueAnalyticsService::class);
        $pricingService = app(SaasCatalogPricingService::class);

        return $schema
            ->components([
                Section::make('Profil Pengguna')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('name')
                            ->label('Nama Lengkap'),
                        TextEntry::make('email')
                            ->label('Email')
                            ->copyable(),
                        TextEntry::make('phone')
                            ->label('No. Telepon')
                            ->placeholder('-'),
                        TextEntry::make('email_verified_at')
                            ->label('Status Verifikasi Email')
                            ->badge()
                            ->state(static fn (User $record): string => $record->email_verified_at !== null
                                ? 'Terverifikasi ('.$record->email_verified_at->format('d M Y H:i').')'
                                : 'Belum Verifikasi')
                            ->color(static fn (User $record): string => $record->email_verified_at !== null ? 'success' : 'warning'),
                        TextEntry::make('created_at')
                            ->label('Tanggal Mendaftar')
                            ->dateTime('d M Y H:i'),
                    ]),

                Section::make('Perusahaan & Paket Terkait')
                    ->schema([
                        TextEntry::make('companies_summary')
                            ->label('Daftar Perusahaan')
                            ->badge()
                            ->state(static fn (User $record): array => static::formatCompanyBadges($record, $analyticsService))
                            ->placeholder('Belum memiliki perusahaan'),
                    ]),

                Section::make('Riwayat Pembayaran Langganan Perusahaan Terkait')
                    ->schema([
                        TextEntry::make('related_invoices')
                            ->label('Tagihan SUB-... Terbaru')
                            ->listWithLineBreaks()
                            ->state(static function (User $record) use ($pricingService): array {
                                $companyIds = $record->companies->pluck('id')->all();
                                if ($companyIds === []) {
                                    return [];
                                }

                                return SaasSubscription::query()
                                    ->withoutGlobalScope('company')
                                    ->with(['company', 'bundle'])
                                    ->whereIn('company_id', $companyIds)
                                    ->latest('created_at')
                                    ->limit(10)
                                    ->get()
                                    ->map(static function (SaasSubscription $sub) use ($pricingService): string {
                                        $companyName = $sub->company?->name ?? '-';
                                        $item = $sub->bundle !== null ? "Paket {$sub->bundle->name}" : 'Modul Add-On';
                                        $amount = $pricingService->formatRupiah((string) $sub->amount);
                                        $status = match ($sub->status) {
                                            SubscriptionStatus::Paid => 'Lunas',
                                            SubscriptionStatus::Pending => 'Menunggu Bayar',
                                            SubscriptionStatus::Expired => 'Kedaluwarsa',
                                            SubscriptionStatus::Cancelled => 'Dibatalkan',
                                            SubscriptionStatus::Failed => 'Gagal',
                                        };
                                        $date = $sub->created_at?->format('d M Y') ?? '-';

                                        return "{$sub->order_number} • {$companyName} • {$item} • {$amount} • {$status} ({$date})";
                                    })
                                    ->all();
                            })
                            ->placeholder('Belum ada transaksi langganan.'),
                    ]),
            ]);
    }

    /**
     * Define the listing table schema for registered platform users.
     */
    public static function table(Table $table): Table
    {
        $analyticsService = app(SaasRevenueAnalyticsService::class);

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')
                    ->label('Nama')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->label('Email')
                    ->copyable()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('verification_status')
                    ->label('Verifikasi Email')
                    ->badge()
                    ->state(static fn (User $record): string => $record->email_verified_at !== null ? 'Terverifikasi' : 'Belum Verifikasi')
                    ->color(static fn (User $record): string => $record->email_verified_at !== null ? 'success' : 'warning'),
                TextColumn::make('companies_and_plans')
                    ->label('Perusahaan & Paket')
                    ->badge()
                    ->state(static fn (User $record): array => static::formatCompanyBadges($record, $analyticsService))
                    ->limitList(3)
                    ->expandableLimitedList()
                    ->placeholder('Belum ada perusahaan'),
                TextColumn::make('created_at')
                    ->label('Tanggal Daftar')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('email_verified')
                    ->label('Status Verifikasi Email')
                    ->nullable()
                    ->queries(
                        true: static fn (Builder $query): Builder => $query->whereNotNull('email_verified_at'),
                        false: static fn (Builder $query): Builder => $query->whereNull('email_verified_at'),
                        blank: static fn (Builder $query): Builder => $query,
                    ),
                Filter::make('created_at')
                    ->label('Rentang Tanggal Daftar')
                    ->schema([
                        DatePicker::make('registered_from')->label('Dari Tanggal'),
                        DatePicker::make('registered_until')->label('Sampai Tanggal'),
                    ])
                    ->query(static function (Builder $query, array $data): Builder {
                        return $query
                            ->when(filled($data['registered_from'] ?? null), static fn (Builder $q): Builder => $q->whereDate('created_at', '>=', (string) $data['registered_from']))
                            ->when(filled($data['registered_until'] ?? null), static fn (Builder $q): Builder => $q->whereDate('created_at', '<=', (string) $data['registered_until']));
                    }),
            ])
            ->recordActions([
                static::makeManualVerifyEmailAction(),
                ViewAction::make()->label('Lihat'),
            ]);
    }

    /**
     * Build the safe Super Admin action to manually verify an unverified user's email and record an audit log entry.
     */
    public static function makeManualVerifyEmailAction(): Action
    {
        return Action::make('verifyEmailManually')
            ->label('Verifikasi Email Manual')
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Verifikasi Email Pengguna Secara Manual?')
            ->modalDescription('Tindakan ini menandai email pengguna sebagai terverifikasi agar dapat langsung login ke panel /app dan dicatat ke Audit Log Admin.')
            ->visible(static fn (User $record): bool => $record->email_verified_at === null)
            ->action(static function (User $record): void {
                $record->forceFill([
                    'email_verified_at' => now(),
                ])->save();

                app(PlatformAuditLogService::class)->record(
                    action: 'user.email_verified_manually',
                    summary: "Memverifikasi email pengguna {$record->name} ({$record->email}) secara manual",
                    subject: $record,
                    metadata: [
                        'email' => $record->email,
                    ],
                );

                Notification::make()
                    ->title("Email {$record->email} berhasil diverifikasi.")
                    ->success()
                    ->send();
            });
    }

    /**
     * Register pages belonging to the PlatformUser resource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListPlatformUsers::route('/'),
            'view' => ViewPlatformUser::route('/{record}'),
        ];
    }

    /**
     * Format concise badges combining company name, user role, and active SaaS plan label.
     *
     * @return list<string>
     */
    private static function formatCompanyBadges(User $user, SaasRevenueAnalyticsService $analyticsService): array
    {
        return $user->companies
            ->map(static function (Company $company) use ($analyticsService): string {
                $rawRole = $company->pivot?->getAttribute('role');
                $roleEnum = $rawRole instanceof CompanyRole
                    ? $rawRole
                    : (is_string($rawRole) ? CompanyRole::tryFrom($rawRole) : null);
                $roleLabel = $roleEnum?->label() ?? ((bool) $company->pivot?->getAttribute('is_owner') ? 'Owner' : 'Staf');
                $planLabel = $analyticsService->resolveCompanyPlanLabel($company);

                return "{$company->name} ({$roleLabel} • {$planLabel})";
            })
            ->values()
            ->all();
    }
}
