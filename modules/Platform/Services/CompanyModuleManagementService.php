<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use App\Models\Company;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;

/**
 * Manages manual Super Admin module entitlements, bundle provisioning, and revocations for tenant companies.
 */
class CompanyModuleManagementService
{
    /**
     * Source identifier recorded when entitlements are mutated manually from the /backoffice panel.
     */
    public const MANUAL_SOURCE = 'backoffice_manual';

    /**
     * Synchronize the full set of active modules for a company without deleting subscription history.
     *
     * @param  array<int, int|string>  $moduleIds
     */
    public function syncCompanyModules(
        Company $company,
        array $moduleIds,
        ?CarbonInterface $expiresAt,
        ?User $actor = null,
        ?string $notes = null,
    ): void {
        $targetIds = $this->normalizeIds($moduleIds);
        $modules = $this->loadAndValidateModules($targetIds);
        $normalizedNotes = $this->normalizeNotes($notes);

        DB::transaction(function () use ($company, $modules, $targetIds, $expiresAt, $actor, $normalizedNotes): void {
            $this->lockCompany($company);
            $existingByModuleId = $this->lockCompanyModules($company);
            $now = now();

            /** Activate or update every selected module entitlement. */
            foreach ($modules as $module) {
                $existing = $existingByModuleId->get((int) $module->getKey());

                $this->upsertActiveEntitlement(
                    company: $company,
                    module: $module,
                    existing: $existing,
                    expiresAt: $expiresAt,
                    activatedAt: $existing instanceof CompanyModule && $existing->activated_at !== null && $existing->isCurrentlyActive()
                        ? $existing->activated_at
                        : $now,
                    actor: $actor,
                    notes: $normalizedNotes,
                );
            }

            /** Safely deactivate previously owned modules that are no longer selected without touching subscriptions. */
            foreach ($existingByModuleId as $moduleId => $existing) {
                if (in_array((int) $moduleId, $targetIds, true)) {
                    continue;
                }

                if ($existing->status === CompanyModuleStatus::Inactive) {
                    continue;
                }

                $this->markEntitlementInactive($existing, $actor, $normalizedNotes);
            }
        });

        $this->clearCompanyModuleCache($company);
    }

    /**
     * Apply all modules defined in a SaaS bundle using merge or replace mode.
     *
     * @return array{activated_count: int, revoked_count: int, module_names: array<int, string>}
     */
    public function applyBundleToCompany(
        Company $company,
        SaasBundle $bundle,
        string $mode = 'merge',
        ?CarbonInterface $expiresAt = null,
        ?User $actor = null,
        ?string $notes = null,
    ): array {
        if (! in_array($mode, ['merge', 'replace'], true)) {
            throw new InvalidArgumentException("Unsupported bundle application mode [{$mode}].");
        }

        $bundleModuleIds = $this->normalizeIds(is_array($bundle->module_ids) ? $bundle->module_ids : []);

        if ($bundleModuleIds === []) {
            throw new InvalidArgumentException("Bundle [{$bundle->name}] does not contain any modules.");
        }

        $bundleModules = $this->loadAndValidateModules($bundleModuleIds);
        $normalizedNotes = $this->normalizeNotes($notes);
        $resolvedNotes = $normalizedNotes ?? "Applied bundle: {$bundle->name}";
        $revokeNote = $normalizedNotes ?? "Replaced by bundle: {$bundle->name}";

        $summary = DB::transaction(function () use (
            $company,
            $bundleModules,
            $bundleModuleIds,
            $mode,
            $expiresAt,
            $actor,
            $resolvedNotes,
            $revokeNote,
        ): array {
            $this->lockCompany($company);
            $existingByModuleId = $this->lockCompanyModules($company);
            $now = now();
            $activatedCount = 0;
            $revokedCount = 0;

            /** Activate or renew all modules contained in the selected bundle. */
            foreach ($bundleModules as $module) {
                $existing = $existingByModuleId->get((int) $module->getKey());

                $this->upsertActiveEntitlement(
                    company: $company,
                    module: $module,
                    existing: $existing,
                    expiresAt: $expiresAt,
                    activatedAt: $existing instanceof CompanyModule && $existing->activated_at !== null && $existing->isCurrentlyActive()
                        ? $existing->activated_at
                        : $now,
                    actor: $actor,
                    notes: $resolvedNotes,
                );

                $activatedCount++;
            }

            /** Revoke active entitlements outside the bundle when replace mode is requested. */
            if ($mode === 'replace') {
                foreach ($existingByModuleId as $moduleId => $existing) {
                    if (in_array((int) $moduleId, $bundleModuleIds, true)) {
                        continue;
                    }

                    if ($existing->status === CompanyModuleStatus::Inactive) {
                        continue;
                    }

                    $wasActive = $existing->isCurrentlyActive();
                    $this->markEntitlementInactive($existing, $actor, $revokeNote);

                    if ($wasActive) {
                        $revokedCount++;
                    }
                }
            }

            return [
                'activated_count' => $activatedCount,
                'revoked_count' => $revokedCount,
                'module_names' => $bundleModules->pluck('name')->values()->all(),
            ];
        });

        $this->clearCompanyModuleCache($company);

        return $summary;
    }

    /**
     * Activate, extend, or revoke access to a single specific module for a company.
     */
    public function updateSingleModuleAccess(
        Company $company,
        SaasModule $module,
        bool $isActive,
        ?CarbonInterface $expiresAt = null,
        ?User $actor = null,
        ?string $notes = null,
    ): void {
        if (! $module->exists) {
            throw new InvalidArgumentException('Target SaaS module must exist in the database.');
        }

        $normalizedNotes = $this->normalizeNotes($notes);

        DB::transaction(function () use ($company, $module, $isActive, $expiresAt, $actor, $normalizedNotes): void {
            $this->lockCompany($company);

            $existing = CompanyModule::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->where('module_id', $module->getKey())
                ->lockForUpdate()
                ->first();

            if ($isActive) {
                $this->upsertActiveEntitlement(
                    company: $company,
                    module: $module,
                    existing: $existing,
                    expiresAt: $expiresAt,
                    activatedAt: $existing instanceof CompanyModule && $existing->activated_at !== null && $existing->isCurrentlyActive()
                        ? $existing->activated_at
                        : now(),
                    actor: $actor,
                    notes: $normalizedNotes,
                );

                return;
            }

            if ($existing instanceof CompanyModule && $existing->status !== CompanyModuleStatus::Inactive) {
                $this->markEntitlementInactive($existing, $actor, $normalizedNotes);
            }
        });

        $this->clearCompanyModuleCache($company);
    }

    /**
     * Resolve the list of module IDs currently active for the given company.
     *
     * @return array<int, int>
     */
    public function resolveActiveModuleIds(Company $company): array
    {
        $now = now();

        return CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('is_active', true)
            ->whereIn('status', [
                CompanyModuleStatus::Active->value,
                CompanyModuleStatus::Trial->value,
            ])
            ->where(function ($query) use ($now): void {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', $now);
            })
            ->pluck('module_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Clear any cached module entitlement entries associated with the company.
     */
    public function clearCompanyModuleCache(Company $company): void
    {
        Cache::forget("company:{$company->getKey()}:active_modules");
    }

    /**
     * Normalize raw module ID inputs into a deduplicated list of positive integers.
     *
     * @param  array<int, int|string>  $moduleIds
     * @return array<int, int>
     */
    private function normalizeIds(array $moduleIds): array
    {
        return array_values(array_unique(array_map(
            static fn (int|string $id): int => (int) $id,
            array_filter($moduleIds, static fn (mixed $id): bool => is_numeric($id) && (int) $id > 0),
        )));
    }

    /**
     * Load and validate that every requested module ID exists in saas_modules.
     *
     * @param  array<int, int>  $moduleIds
     * @return Collection<int, SaasModule>
     */
    private function loadAndValidateModules(array $moduleIds): Collection
    {
        if ($moduleIds === []) {
            return new Collection;
        }

        $modules = SaasModule::query()
            ->whereIn('id', $moduleIds)
            ->orderBy('name')
            ->get();

        if ($modules->count() !== count($moduleIds)) {
            throw new InvalidArgumentException('One or more requested SaaS module IDs do not exist.');
        }

        return $modules;
    }

    /**
     * Acquire a pessimistic row lock on the target company to serialize concurrent entitlement mutations.
     */
    private function lockCompany(Company $company): void
    {
        Company::query()
            ->whereKey($company->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Acquire pessimistic row locks on all existing company_modules rows for the company.
     *
     * @return Collection<int, CompanyModule>
     */
    private function lockCompanyModules(Company $company): Collection
    {
        return CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->lockForUpdate()
            ->get()
            ->keyBy('module_id');
    }

    /**
     * Create or update an active module entitlement row with manual audit metadata.
     */
    private function upsertActiveEntitlement(
        Company $company,
        SaasModule $module,
        ?CompanyModule $existing,
        ?CarbonInterface $expiresAt,
        CarbonInterface $activatedAt,
        ?User $actor,
        ?string $notes,
    ): void {
        if ($existing instanceof CompanyModule) {
            $existing->forceFill([
                'status' => CompanyModuleStatus::Active,
                'is_active' => true,
                'is_trial' => false,
                'activated_at' => $activatedAt,
                'expires_at' => $expiresAt,
                'source' => self::MANUAL_SOURCE,
                'assigned_by' => $actor?->getKey(),
                'notes' => $notes ?? $existing->notes,
            ])->save();

            return;
        }

        CompanyModule::query()
            ->withoutGlobalScope('company')
            ->create([
                'company_id' => $company->getKey(),
                'module_id' => $module->getKey(),
                'status' => CompanyModuleStatus::Active,
                'is_active' => true,
                'is_trial' => false,
                'activated_at' => $activatedAt,
                'expires_at' => $expiresAt,
                'source' => self::MANUAL_SOURCE,
                'assigned_by' => $actor?->getKey(),
                'notes' => $notes,
            ]);
    }

    /**
     * Mark an existing company module entitlement inactive while preserving audit history.
     */
    private function markEntitlementInactive(
        CompanyModule $entitlement,
        ?User $actor,
        ?string $notes,
    ): void {
        $entitlement->forceFill([
            'status' => CompanyModuleStatus::Inactive,
            'is_active' => false,
            'source' => self::MANUAL_SOURCE,
            'assigned_by' => $actor?->getKey(),
            'notes' => $notes ?? $entitlement->notes,
        ])->save();
    }

    /**
     * Trim optional admin notes and convert empty strings to null.
     */
    private function normalizeNotes(?string $notes): ?string
    {
        if ($notes === null) {
            return null;
        }

        $trimmed = trim($notes);

        return $trimmed !== '' ? $trimmed : null;
    }
}
