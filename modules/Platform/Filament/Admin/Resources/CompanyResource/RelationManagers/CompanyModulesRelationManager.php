<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\CompanyResource\RelationManagers;

use App\Models\Company;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Filament\Admin\Resources\CompanyResource;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Services\CompanyModuleManagementService;
use Modules\Platform\Services\PlatformAuditLogService;

/**
 * Manages individual SaaS module entitlements, expirations, and revocations for a Company in /backoffice.
 */
class CompanyModulesRelationManager extends RelationManager
{
    /**
     * The Eloquent relationship name on the parent Company model.
     */
    protected static string $relationship = 'companyModules';

    /**
     * The heading displayed above the module entitlements table.
     */
    protected static ?string $title = 'Modul Perusahaan';

    /**
     * Allow Super Admin module management actions even when embedded on ViewCompany.
     */
    public function isReadOnly(): bool
    {
        return false;
    }

    /**
     * Define the company modules table with add, bundle, update expiry, and revoke actions.
     */
    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query
                ->withoutGlobalScope('company')
                ->with('module'))
            ->defaultSort('id', 'asc')
            ->columns([
                TextColumn::make('module.name')
                    ->label('Nama Modul')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('module.slug')
                    ->label('Slug')
                    ->badge()
                    ->searchable(),
                TextColumn::make('effective_status')
                    ->label('Status')
                    ->badge()
                    ->state(static fn (CompanyModule $record): string => static::resolveStatusLabel($record))
                    ->color(static fn (CompanyModule $record): string => static::resolveStatusColor($record)),
                TextColumn::make('expires_at')
                    ->label('Masa Berlaku')
                    ->state(static fn (CompanyModule $record): string => $record->expires_at?->format('d M Y H:i') ?? 'Tanpa Batas'),
                TextColumn::make('source')
                    ->label('Sumber')
                    ->badge()
                    ->formatStateUsing(static fn (?string $state): string => match ($state) {
                        CompanyModuleManagementService::MANUAL_SOURCE => 'Manual Backoffice',
                        default => 'Langganan / Seeder',
                    })
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('Terakhir Diperbarui')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
            ])
            ->headerActions([
                Action::make('addModule')
                    ->label('Tambah Modul')
                    ->icon(Heroicon::OutlinedPlusCircle)
                    ->color('primary')
                    ->modalWidth('lg')
                    ->schema([
                        Select::make('module_id')
                            ->label('Pilih Modul')
                            ->options(fn (): array => $this->availableModuleOptions())
                            ->searchable()
                            ->preload()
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
                            ->maxLength(500),
                    ])
                    ->action(function (array $data): void {
                        /** @var Company $company */
                        $company = $this->getOwnerRecord();
                        $module = SaasModule::query()->findOrFail((int) $data['module_id']);
                        $expiresAt = (bool) ($data['is_lifetime'] ?? false)
                            ? null
                            : Carbon::parse((string) $data['expires_at']);

                        /** @var User|null $actor */
                        $actor = Auth::user();

                        app(CompanyModuleManagementService::class)->updateSingleModuleAccess(
                            company: $company,
                            module: $module,
                            isActive: true,
                            expiresAt: $expiresAt,
                            actor: $actor,
                            notes: isset($data['notes']) ? (string) $data['notes'] : null,
                        );

                        app(PlatformAuditLogService::class)->record(
                            action: 'company.modules_updated',
                            summary: "Mengaktifkan modul {$module->name} untuk perusahaan {$company->name}",
                            subject: $company,
                            metadata: ['module_slug' => $module->slug, 'is_active' => true],
                            actor: $actor,
                        );

                        Notification::make()
                            ->title("Modul {$module->name} diaktifkan.")
                            ->success()
                            ->send();
                    }),
                CompanyResource::makeApplyBundleAction(
                    static fn (self $livewire): Company => $livewire->getOwnerRecord(),
                ),
            ])
            ->recordActions([
                Action::make('updateAccess')
                    ->label('Ubah Masa Aktif')
                    ->icon(Heroicon::OutlinedCalendarDays)
                    ->color('gray')
                    ->modalWidth('lg')
                    ->fillForm(static fn (CompanyModule $record): array => [
                        'is_active' => true,
                        'is_lifetime' => $record->expires_at === null,
                        'expires_at' => $record->expires_at ?? now()->addDays(30),
                        'notes' => $record->notes,
                    ])
                    ->schema([
                        Toggle::make('is_active')
                            ->label('Status Modul Aktif')
                            ->default(true)
                            ->live(),
                        Toggle::make('is_lifetime')
                            ->label('Aktif Tanpa Batas Waktu')
                            ->live()
                            ->visible(static fn (Get $get): bool => (bool) $get('is_active')),
                        DateTimePicker::make('expires_at')
                            ->label('Tanggal Kedaluwarsa')
                            ->native(false)
                            ->seconds(false)
                            ->visible(static fn (Get $get): bool => (bool) $get('is_active') && ! (bool) $get('is_lifetime'))
                            ->required(static fn (Get $get): bool => (bool) $get('is_active') && ! (bool) $get('is_lifetime')),
                        Textarea::make('notes')
                            ->label('Catatan Admin (Opsional)')
                            ->rows(2)
                            ->maxLength(500),
                    ])
                    ->action(function (CompanyModule $record, array $data): void {
                        /** @var Company $company */
                        $company = $this->getOwnerRecord();
                        $module = $record->module;

                        if (! $module instanceof SaasModule) {
                            return;
                        }

                        $isActive = (bool) ($data['is_active'] ?? true);
                        $expiresAt = ! $isActive || (bool) ($data['is_lifetime'] ?? false)
                            ? null
                            : Carbon::parse((string) $data['expires_at']);

                        /** @var User|null $actor */
                        $actor = Auth::user();

                        app(CompanyModuleManagementService::class)->updateSingleModuleAccess(
                            company: $company,
                            module: $module,
                            isActive: $isActive,
                            expiresAt: $expiresAt,
                            actor: $actor,
                            notes: isset($data['notes']) ? (string) $data['notes'] : null,
                        );

                        app(PlatformAuditLogService::class)->record(
                            action: 'company.modules_updated',
                            summary: "Memperbarui akses modul {$module->name} untuk perusahaan {$company->name}",
                            subject: $company,
                            metadata: ['module_slug' => $module->slug, 'is_active' => $isActive],
                            actor: $actor,
                        );

                        Notification::make()
                            ->title("Masa aktif {$module->name} diperbarui.")
                            ->success()
                            ->send();
                    }),
                Action::make('revokeModule')
                    ->label('Cabut Modul')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(static fn (CompanyModule $record): string => 'Cabut Modul '.($record->module?->name ?? ''))
                    ->modalDescription('Modul akan langsung dinonaktifkan dan tidak dapat diakses oleh tenant. Riwayat transaksi langganan tetap aman.')
                    ->visible(static fn (CompanyModule $record): bool => $record->status !== CompanyModuleStatus::Inactive)
                    ->action(function (CompanyModule $record): void {
                        /** @var Company $company */
                        $company = $this->getOwnerRecord();
                        $module = $record->module;

                        if (! $module instanceof SaasModule) {
                            return;
                        }

                        /** @var User|null $actor */
                        $actor = Auth::user();

                        app(CompanyModuleManagementService::class)->updateSingleModuleAccess(
                            company: $company,
                            module: $module,
                            isActive: false,
                            expiresAt: null,
                            actor: $actor,
                            notes: 'Dicabut manual dari panel /backoffice',
                        );

                        app(PlatformAuditLogService::class)->record(
                            action: 'company.modules_updated',
                            summary: "Mencabut modul {$module->name} dari perusahaan {$company->name}",
                            subject: $company,
                            metadata: ['module_slug' => $module->slug, 'is_active' => false],
                            actor: $actor,
                        );

                        Notification::make()
                            ->title("Modul {$module->name} dicabut.")
                            ->warning()
                            ->send();
                    }),
            ]);
    }

    /**
     * Build selectable SaaS module options prioritizing modules not yet active on the company.
     *
     * @return array<int, string>
     */
    private function availableModuleOptions(): array
    {
        /** @var Company $company */
        $company = $this->getOwnerRecord();
        $activeIds = app(CompanyModuleManagementService::class)->resolveActiveModuleIds($company);

        return SaasModule::query()
            ->whereNotIn('id', $activeIds)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * Resolve the Indonesian status badge label for a company module entitlement row.
     */
    private static function resolveStatusLabel(CompanyModule $entitlement): string
    {
        if ($entitlement->isCurrentlyActive()) {
            return 'Aktif';
        }

        if ($entitlement->status === CompanyModuleStatus::Inactive) {
            return 'Nonaktif';
        }

        return 'Kedaluwarsa';
    }

    /**
     * Resolve the semantic Filament badge color for a company module entitlement row.
     */
    private static function resolveStatusColor(CompanyModule $entitlement): string
    {
        if ($entitlement->isCurrentlyActive()) {
            return 'success';
        }

        if ($entitlement->status === CompanyModuleStatus::Inactive) {
            return 'gray';
        }

        return 'danger';
    }
}
