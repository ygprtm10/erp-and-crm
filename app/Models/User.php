<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Enums\CompanyRole;
use Modules\Platform\Models\CompanyUser;

/**
 * Global authentication user model supporting Super Admin and multi-tenant panel access.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property bool $is_super_admin
 */
#[Fillable(['name', 'email', 'phone', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser, HasTenants, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use Notifiable;

    /**
     * Per-request cache of resolved CompanyRole values keyed by company_id to avoid redundant pivot lookups.
     *
     * @var array<int, CompanyRole|null>
     */
    private array $resolvedCompanyRoles = [];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
        ];
    }

    /**
     * Define the companies this user belongs to via the company_user pivot.
     */
    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class, 'company_user')
            ->using(CompanyUser::class)
            ->withPivot(['branch_id', 'role_id', 'role', 'is_owner', 'dashboard_preferences'])
            ->withTimestamps();
    }

    /**
     * Resolve this user's assigned CompanyRole within the specified tenant company with lightweight per-request caching.
     */
    public function roleForCompany(Company $company): ?CompanyRole
    {
        $companyId = (int) $company->getKey();

        if (array_key_exists($companyId, $this->resolvedCompanyRoles)) {
            return $this->resolvedCompanyRoles[$companyId];
        }

        if ($this->relationLoaded('companies')) {
            /** @var Company|null $loadedCompany */
            $loadedCompany = $this->companies->firstWhere('id', $companyId);
            if ($loadedCompany instanceof Company) {
                $pivotRole = $loadedCompany->pivot?->getAttribute('role');
                $resolved = $pivotRole instanceof CompanyRole
                    ? $pivotRole
                    : (is_string($pivotRole) ? CompanyRole::tryFrom($pivotRole) : null);

                return $this->resolvedCompanyRoles[$companyId] = $resolved ?? CompanyRole::Owner;
            }
        }

        $pivotRow = DB::table('company_user')
            ->select(['role', 'is_owner'])
            ->where('company_id', $companyId)
            ->where('user_id', $this->getKey())
            ->first();

        if ($pivotRow === null) {
            return $this->resolvedCompanyRoles[$companyId] = null;
        }

        $rawRole = is_string($pivotRow->role) ? CompanyRole::tryFrom($pivotRow->role) : null;

        return $this->resolvedCompanyRoles[$companyId] = $rawRole ?? CompanyRole::Owner;
    }

    /**
     * Clear the cached company role lookup for one company or all companies on this User instance.
     */
    public function clearCompanyRoleCache(?int $companyId = null): void
    {
        if ($companyId === null) {
            $this->resolvedCompanyRoles = [];

            return;
        }

        unset($this->resolvedCompanyRoles[$companyId]);
    }

    /**
     * Determine whether this user holds the specified CompanyPermission within the given tenant company.
     */
    public function hasCompanyPermission(Company $company, CompanyPermission $permission): bool
    {
        if ((bool) $this->is_super_admin) {
            return true;
        }

        $role = $this->roleForCompany($company);

        return $role instanceof CompanyRole && $role->hasPermission($permission);
    }

    /**
     * Determine whether this user is an Owner of the given tenant company.
     */
    public function isCompanyOwner(Company $company): bool
    {
        return $this->roleForCompany($company) === CompanyRole::Owner;
    }

    /**
     * Determine whether the user is permitted to access the given Filament panel.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return match ($panel->getId()) {
            'admin' => (bool) $this->is_super_admin,
            'app', 'pos' => true,
            default => false,
        };
    }

    /**
     * Return all active tenant companies accessible by this user on the given panel.
     *
     * @return Collection<int, Company>
     */
    public function getTenants(Panel $panel): Collection
    {
        return $this->companies()
            ->where('is_active', true)
            ->get();
    }

    /**
     * Verify whether the user can access the specified tenant company.
     */
    public function canAccessTenant(Model $tenant): bool
    {
        /** Reject non-Company models and deactivated companies immediately. */
        if (! $tenant instanceof Company || ! $tenant->is_active) {
            return false;
        }

        return $this->companies()
            ->where('companies.id', $tenant->getKey())
            ->exists();
    }
}
