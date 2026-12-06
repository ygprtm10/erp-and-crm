<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Tenant\Resources;

use App\Models\Company;
use App\Models\User;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Enums\CompanyRole;
use Modules\Platform\Filament\Concerns\RequiresCompanyPermission;
use Modules\Platform\Filament\Tenant\Resources\CompanyStaffResource\Pages\ListCompanyStaff;
use Modules\Platform\Services\CompanyStaffService;
use UnitEnum;

/**
 * Owner-only tenant staff directory for adding staff, changing CompanyRole assignments, and detaching members safely.
 */
class CompanyStaffResource extends Resource
{
    use RequiresCompanyPermission;

    /**
     * The Eloquent model managed by this resource.
     */
    protected static ?string $model = User::class;

    /**
     * Explicit route slug inside the tenant panel.
     */
    protected static ?string $slug = 'staff';

    /**
     * Disable Filament's automatic global tenant scope on global App\Models\User; strict tenant isolation is enforced explicitly in getEloquentQuery().
     */
    protected static bool $isScopedToTenant = false;

    /**
     * The sidebar navigation icon for this resource.
     */
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    /**
     * The navigation label displayed in the tenant sidebar.
     */
    protected static ?string $navigationLabel = 'Kelola Staf';

    /**
     * The navigation group in the tenant sidebar.
     */
    protected static string|UnitEnum|null $navigationGroup = 'Langganan & Pengaturan';

    /**
     * Sort order inside the Langganan & Pengaturan navigation group.
     */
    protected static ?int $navigationSort = 6;

    /**
     * Return the CompanyPermission required to manage company staff.
     */
    public static function requiredCompanyPermission(): CompanyPermission
    {
        return CompanyPermission::ManageStaff;
    }

    /**
     * Return singular Indonesian model label.
     */
    public static function getModelLabel(): string
    {
        return 'Staf Perusahaan';
    }

    /**
     * Return plural Indonesian model label.
     */
    public static function getPluralModelLabel(): string
    {
        return 'Kelola Staf';
    }

    /**
     * Staff creation is handled through the modal header action on ListCompanyStaff.
     */
    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Prevent direct model edits outside CompanyStaffService actions.
     */
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /**
     * Prevent deleting global User records directly via Filament DeleteAction.
     */
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /**
     * Strictly scope staff rows to members attached to the active Filament tenant company.
     */
    public static function getEloquentQuery(): Builder
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Company) {
            return parent::getEloquentQuery()->whereRaw('1 = 0');
        }

        $companyId = (int) $tenant->getKey();

        return parent::getEloquentQuery()
            ->whereHas('companies', static fn (Builder $query): Builder => $query->where('companies.id', $companyId))
            ->with(['companies' => static fn ($query) => $query->where('companies.id', $companyId)]);
    }

    /**
     * Define the staff listing table and Owner role-management actions.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->label('Nama Staf')
                    ->weight('semibold')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->label('Email')
                    ->copyable()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('company_role')
                    ->label('Peran')
                    ->badge()
                    ->state(static function (User $record): string {
                        $tenant = Filament::getTenant();
                        $role = $tenant instanceof Company ? $record->roleForCompany($tenant) : null;

                        return $role?->label() ?? '-';
                    })
                    ->color(static function (User $record): string {
                        $tenant = Filament::getTenant();
                        $role = $tenant instanceof Company ? $record->roleForCompany($tenant) : null;

                        return $role?->color() ?? 'gray';
                    }),
                TextColumn::make('joined_at')
                    ->label('Tanggal Bergabung')
                    ->state(static function (User $record): ?string {
                        $tenant = Filament::getTenant();
                        if (! $tenant instanceof Company) {
                            return null;
                        }

                        /** @var Company|null $membership */
                        $membership = $record->companies->firstWhere('id', $tenant->getKey());
                        $createdAt = $membership?->pivot?->getAttribute('created_at');

                        return $createdAt !== null
                            ? Carbon::parse((string) $createdAt)->translatedFormat('d M Y')
                            : null;
                    })
                    ->placeholder('-'),
            ])
            ->recordActions([
                Action::make('changeRole')
                    ->label('Ubah Peran')
                    ->icon(Heroicon::OutlinedKey)
                    ->color('primary')
                    ->modalHeading(static fn (User $record): string => 'Ubah Peran • '.$record->name)
                    ->modalSubmitActionLabel('Simpan Peran')
                    ->schema([
                        Radio::make('role')
                            ->label('Pilih Peran Baru')
                            ->required()
                            ->options(CompanyRole::options())
                            ->descriptions(CompanyRole::descriptions())
                            ->default(static function (User $record): string {
                                $tenant = Filament::getTenant();

                                return ($tenant instanceof Company ? $record->roleForCompany($tenant)?->value : null)
                                    ?? CompanyRole::Cashier->value;
                            }),
                    ])
                    ->action(function (User $record, array $data, Action $action): void {
                        $tenant = Filament::getTenant();
                        $actor = Auth::user();

                        if (! $tenant instanceof Company || ! $actor instanceof User) {
                            abort(403);
                        }

                        $newRole = CompanyRole::tryFrom((string) ($data['role'] ?? ''));
                        if (! $newRole instanceof CompanyRole) {
                            Notification::make()->title('Peran tidak valid.')->danger()->send();
                            $action->halt();
                        }

                        try {
                            app(CompanyStaffService::class)->updateStaffRole($tenant, $actor, $record, $newRole);

                            Notification::make()
                                ->title("Peran {$record->name} berhasil diubah menjadi {$newRole->label()}.")
                                ->success()
                                ->send();
                        } catch (DomainException|AuthorizationException $exception) {
                            Notification::make()->title($exception->getMessage())->danger()->send();
                            $action->halt();
                        }
                    }),
                Action::make('removeStaff')
                    ->label('Keluarkan dari Perusahaan')
                    ->icon(Heroicon::OutlinedUserMinus)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Keluarkan Staf dari Perusahaan')
                    ->modalDescription(static fn (User $record): string => "Apakah Anda yakin ingin mencabut akses {$record->name} dari perusahaan ini? Akun global pengguna tidak akan dihapus.")
                    ->modalSubmitActionLabel('Ya, Keluarkan')
                    ->visible(static function (User $record): bool {
                        $tenant = Filament::getTenant();

                        return $tenant instanceof Company
                            && app(CompanyStaffService::class)->canDemoteOrRemove($tenant, $record);
                    })
                    ->action(function (User $record, Action $action): void {
                        $tenant = Filament::getTenant();
                        $actor = Auth::user();

                        if (! $tenant instanceof Company || ! $actor instanceof User) {
                            abort(403);
                        }

                        try {
                            app(CompanyStaffService::class)->removeStaff($tenant, $actor, $record);

                            Notification::make()
                                ->title("{$record->name} telah dikeluarkan dari perusahaan.")
                                ->warning()
                                ->send();
                        } catch (DomainException|AuthorizationException $exception) {
                            Notification::make()->title($exception->getMessage())->danger()->send();
                            $action->halt();
                        }
                    }),
            ]);
    }

    /**
     * Register the single staff list page for this resource.
     *
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListCompanyStaff::route('/'),
        ];
    }
}

