<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Accounting\Services\DefaultChartOfAccountsProvisioner;
use Modules\Core\Models\Branch;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Enums\CompanyRole;
use Modules\Platform\Enums\PaymentGatewayMode;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Models\SaasModule;

/**
 * Provisions newly registered tenant companies with default branch, settings, COA, and anti-abuse 14-day free trial.
 */
class CompanyProvisioningService
{
    /**
     * Standard length of the initial self-service free trial in days.
     */
    public const TRIAL_DAYS = 14;

    /**
     * Source tag persisted on company_modules provisioned via self-service onboarding trial.
     */
    public const TRIAL_SOURCE = 'self_service_trial';

    /**
     * Source tag persisted on company_modules extended by a Super Admin from /backoffice.
     */
    public const TRIAL_EXTENSION_SOURCE = 'backoffice_trial_extension';

    /**
     * Default Kledo-aligned add-on module slugs unlocked during the 14-day Elite free trial.
     *
     * @var list<string>
     */
    public const TRIAL_MODULE_SLUGS = [
        'accounting',
        'inventory',
        'pos',
    ];

    /**
     * Fallback metadata used if a trial module row has not yet been seeded into saas_modules.
     *
     * @var array<string, array{name: string, monthly_price: string}>
     */
    private const DEFAULT_MODULE_DEFINITIONS = [
        'accounting' => [
            'name' => 'Akuntansi & Laporan Keuangan',
            'monthly_price' => '149000.0000',
        ],
        'inventory' => [
            'name' => 'Inventori & Stok Gudang',
            'monthly_price' => '79000.0000',
        ],
        'pos' => [
            'name' => 'Kasir POS',
            'monthly_price' => '99000.0000',
        ],
    ];

    /**
     * Inject the standard COA provisioner and module cache management service.
     */
    public function __construct(
        private readonly DefaultChartOfAccountsProvisioner $coaProvisioner,
        private readonly CompanyModuleManagementService $moduleManagementService,
    ) {}

    /**
     * Atomically provision a new tenant company, owner role, main branch, settings, standard COA, and eligible 14-day trial.
     *
     * @param  array<string, mixed>  $data
     */
    public function provision(User $owner, array $data): Company
    {
        $companyName = trim((string) ($data['name'] ?? ''));

        if ($companyName === '') {
            throw new InvalidArgumentException('Company name is required for provisioning.');
        }

        $timezone = $this->normalizeTimezone($data['timezone'] ?? null);
        $phone = $this->normalizeNullableText($data['phone'] ?? null);
        $address = $this->normalizeNullableText($data['address'] ?? null);

        $company = DB::transaction(function () use ($owner, $companyName, $timezone, $phone, $address): Company {
            $hasPriorTrial = $this->hasOwnerReceivedPriorTrial($owner);
            $now = now();
            $trialEndsAt = $hasPriorTrial ? null : $now->copy()->addDays(self::TRIAL_DAYS);
            $slug = $this->generateUniqueSlug($companyName);

            /** 1. Create the tenant Company record with unique slug and trial boundary when eligible. */
            $company = Company::query()->create([
                'name' => $companyName,
                'slug' => $slug,
                'is_active' => true,
                'trial_ends_at' => $trialEndsAt,
            ]);

            /** 2. Attach the creator as the tenant Owner in company_user. */
            $company->users()->syncWithoutDetaching([
                $owner->getKey() => [
                    'role' => CompanyRole::Owner->value,
                    'is_owner' => true,
                ],
            ]);

            /** 3. Provision the default main branch/warehouse ("Pusat"). */
            Branch::query()
                ->withoutGlobalScope('company')
                ->firstOrCreate(
                    [
                        'company_id' => $company->getKey(),
                        'code' => 'MAIN',
                    ],
                    [
                        'name' => 'Pusat',
                        'phone' => $phone,
                        'address' => $address,
                        'is_main' => true,
                    ],
                );

            /** 4. Create default Zero-Fund-Holding CompanySetting (manual_only mode by default). */
            CompanySetting::query()
                ->withoutGlobalScope('company')
                ->firstOrCreate(
                    ['company_id' => $company->getKey()],
                    [
                        'currency' => 'IDR',
                        'tax_rate' => '0.00',
                        'timezone' => $timezone,
                        'phone' => $phone,
                        'address' => $address,
                        'payment_gateway_mode' => PaymentGatewayMode::ManualOnly,
                        'midtrans_is_production' => false,
                        'invoice_prefix' => 'INV-',
                    ],
                );

            /** 5. Provision complete Indonesian Chart of Accounts ready for immediate operational use. */
            $this->coaProvisioner->provisionForCompany($company);

            /** 6. Grant 14-day Elite free trial only for the owner's first trial-eligible company. */
            if (! $hasPriorTrial && $trialEndsAt !== null) {
                $modules = $this->resolveTrialModules();

                foreach ($modules as $module) {
                    CompanyModule::query()
                        ->withoutGlobalScope('company')
                        ->updateOrCreate(
                            [
                                'company_id' => $company->getKey(),
                                'module_id' => $module->getKey(),
                            ],
                            [
                                'status' => CompanyModuleStatus::Trial,
                                'is_active' => true,
                                'is_trial' => true,
                                'activated_at' => $now,
                                'expires_at' => $trialEndsAt,
                                'source' => self::TRIAL_SOURCE,
                                'notes' => 'Free Trial '.self::TRIAL_DAYS.' Hari Otomatis',
                            ],
                        );
                }
            }

            return $company;
        });

        $owner->clearCompanyRoleCache((int) $company->getKey());
        $this->moduleManagementService->clearCompanyModuleCache($company);

        return $company->refresh();
    }

    /**
     * Extend a company's free trial by the requested number of days from max(now(), trial_ends_at) and reactivate trial modules.
     */
    public function extendTrial(Company $company, User $superAdmin, int $extraDays): void
    {
        if ($extraDays <= 0) {
            throw new InvalidArgumentException('Trial extension duration must be greater than zero days.');
        }

        DB::transaction(function () use ($company, $superAdmin, $extraDays): void {
            /** @var Company $lockedCompany */
            $lockedCompany = Company::query()
                ->whereKey($company->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $now = now();
            $baseTime = $lockedCompany->trial_ends_at !== null && $lockedCompany->trial_ends_at->isFuture()
                ? $lockedCompany->trial_ends_at->copy()
                : $now->copy();

            $newTrialEndsAt = $baseTime->addDays($extraDays);

            $lockedCompany->forceFill([
                'trial_ends_at' => $newTrialEndsAt,
            ])->save();

            $modules = $this->resolveTrialModules();

            foreach ($modules as $module) {
                $existing = CompanyModule::query()
                    ->withoutGlobalScope('company')
                    ->where('company_id', $lockedCompany->getKey())
                    ->where('module_id', $module->getKey())
                    ->lockForUpdate()
                    ->first();

                /** Never downgrade an active paid non-trial module back into a trial entitlement. */
                if ($existing instanceof CompanyModule && ! $existing->is_trial && $existing->isCurrentlyActive()) {
                    continue;
                }

                CompanyModule::query()
                    ->withoutGlobalScope('company')
                    ->updateOrCreate(
                        [
                            'company_id' => $lockedCompany->getKey(),
                            'module_id' => $module->getKey(),
                        ],
                        [
                            'status' => CompanyModuleStatus::Trial,
                            'is_active' => true,
                            'is_trial' => true,
                            'activated_at' => $existing?->activated_at ?? $now,
                            'expires_at' => $newTrialEndsAt,
                            'source' => self::TRIAL_EXTENSION_SOURCE,
                            'assigned_by' => $superAdmin->getKey(),
                            'notes' => "Perpanjangan trial +{$extraDays} hari oleh {$superAdmin->name}",
                        ],
                    );
            }
        });

        $this->moduleManagementService->clearCompanyModuleCache($company);
    }

    /**
     * Determine whether the given user already owns another company that previously received a free trial.
     */
    public function hasOwnerReceivedPriorTrial(User $owner): bool
    {
        return Company::query()
            ->whereNotNull('trial_ends_at')
            ->whereHas('users', static function (Builder $query) use ($owner): void {
                $query->where('users.id', $owner->getKey())
                    ->where(static function (Builder $pivotQuery): void {
                        $pivotQuery->where('company_user.role', CompanyRole::Owner->value)
                            ->orWhere('company_user.is_owner', true);
                    });
            })
            ->exists();
    }

    /**
     * Generate a unique URL-safe slug from the company name by appending -2, -3, etc. on collision.
     */
    private function generateUniqueSlug(string $companyName): string
    {
        $baseSlug = Str::slug($companyName);

        if ($baseSlug === '') {
            $baseSlug = 'perusahaan';
        }

        $candidate = $baseSlug;
        $suffix = 2;

        while (Company::query()->where('slug', $candidate)->exists()) {
            $candidate = "{$baseSlug}-{$suffix}";
            $suffix++;
        }

        return $candidate;
    }

    /**
     * Load the 3 add-on SaaS modules included in the free trial, ensuring their catalog rows exist.
     *
     * @return Collection<int, SaasModule>
     */
    private function resolveTrialModules(): Collection
    {
        $modules = SaasModule::query()
            ->whereIn('slug', self::TRIAL_MODULE_SLUGS)
            ->get()
            ->keyBy('slug');

        foreach (self::TRIAL_MODULE_SLUGS as $slug) {
            if ($modules->has($slug)) {
                continue;
            }

            $definition = self::DEFAULT_MODULE_DEFINITIONS[$slug];

            $modules->put(
                $slug,
                SaasModule::query()->firstOrCreate(
                    ['slug' => $slug],
                    [
                        'name' => $definition['name'],
                        'monthly_price' => $definition['monthly_price'],
                        'required_modules' => null,
                    ],
                ),
            );
        }

        return $modules->values();
    }

    /**
     * Normalize optional timezone input with Asia/Jakarta as safe default.
     */
    private function normalizeTimezone(mixed $rawTimezone): string
    {
        $timezone = trim((string) ($rawTimezone ?? ''));
        $allowed = [
            'Asia/Jakarta',
            'Asia/Makassar',
            'Asia/Jayapura',
            'UTC',
        ];

        return in_array($timezone, $allowed, true) ? $timezone : 'Asia/Jakarta';
    }

    /**
     * Trim optional text inputs and return null when blank.
     */
    private function normalizeNullableText(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed !== '' ? $trimmed : null;
    }
}

