<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use App\Models\Company;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Platform\Enums\CompanyRole;

/**
 * Manages tenant-scoped staff onboarding, role updates, and safe detachment with strict anti-lockout and cross-tenant isolation guarantees.
 */
class CompanyStaffService
{
    /**
     * Create a new user account or attach an existing global user to the target company with the specified CompanyRole.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function addOrAttachStaff(
        Company $company,
        User $actor,
        string $name,
        string $email,
        CompanyRole $role,
        ?string $password = null,
    ): User {
        $this->assertCanManageStaff($company, $actor);

        $normalizedEmail = strtolower(trim($email));
        $normalizedName = trim($name);

        if ($normalizedEmail === '' || ! filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages([
                'email' => 'Format alamat email tidak valid.',
            ]);
        }

        if ($normalizedName === '') {
            throw ValidationException::withMessages([
                'name' => 'Nama staf wajib diisi.',
            ]);
        }

        return DB::transaction(function () use ($company, $normalizedName, $normalizedEmail, $role, $password): User {
            $existingUser = User::query()
                ->withoutGlobalScopes()
                ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
                ->first();

            if ($existingUser instanceof User) {
                $alreadyMember = DB::table('company_user')
                    ->where('company_id', $company->getKey())
                    ->where('user_id', $existingUser->getKey())
                    ->exists();

                if ($alreadyMember) {
                    throw ValidationException::withMessages([
                        'email' => 'Pengguna dengan email ini sudah terdaftar sebagai staf di perusahaan ini.',
                    ]);
                }

                /** Attach existing global user strictly without altering their password or exposing other tenants. */
                $company->users()->attach($existingUser->getKey(), [
                    'role' => $role->value,
                    'is_owner' => $role === CompanyRole::Owner,
                ]);

                $existingUser->clearCompanyRoleCache((int) $company->getKey());

                return $existingUser;
            }

            $plainPassword = trim((string) ($password ?? ''));
            if (strlen($plainPassword) < 8) {
                throw ValidationException::withMessages([
                    'password' => 'Password wajib diisi minimal 8 karakter untuk membuat akun staf baru.',
                ]);
            }

            $user = new User;
            $user->name = $normalizedName;
            $user->email = $normalizedEmail;
            $user->password = Hash::make($plainPassword);
            $user->email_verified_at = now();
            $user->is_super_admin = false;
            $user->save();

            $company->users()->attach($user->getKey(), [
                'role' => $role->value,
                'is_owner' => $role === CompanyRole::Owner,
            ]);

            $user->clearCompanyRoleCache((int) $company->getKey());

            return $user;
        });
    }

    /**
     * Update an existing tenant staff member's CompanyRole while preventing last-owner lockout and cross-tenant tampering.
     *
     * @throws AuthorizationException
     * @throws DomainException
     */
    public function updateStaffRole(
        Company $company,
        User $actor,
        User $targetUser,
        CompanyRole $newRole,
    ): void {
        $this->assertCanManageStaff($company, $actor);

        DB::transaction(function () use ($company, $targetUser, $newRole): void {
            $memberships = DB::table('company_user')
                ->where('company_id', $company->getKey())
                ->lockForUpdate()
                ->get();

            $targetMembership = $memberships->firstWhere('user_id', $targetUser->getKey());
            if ($targetMembership === null) {
                throw new DomainException('Pengguna tersebut bukan anggota perusahaan ini.');
            }

            $currentRole = is_string($targetMembership->role)
                ? (CompanyRole::tryFrom($targetMembership->role) ?? CompanyRole::Owner)
                : CompanyRole::Owner;

            if ($currentRole === CompanyRole::Owner && $newRole !== CompanyRole::Owner) {
                $ownerCount = $memberships->filter(
                    static fn (object $row): bool => (is_string($row->role) ? $row->role : CompanyRole::Owner->value) === CompanyRole::Owner->value,
                )->count();

                if ($ownerCount <= 1) {
                    throw new DomainException('Tidak dapat mengubah peran satu-satunya Pemilik Usaha tersisa di perusahaan ini.');
                }
            }

            DB::table('company_user')
                ->where('company_id', $company->getKey())
                ->where('user_id', $targetUser->getKey())
                ->update([
                    'role' => $newRole->value,
                    'is_owner' => $newRole === CompanyRole::Owner,
                    'updated_at' => now(),
                ]);

            $targetUser->clearCompanyRoleCache((int) $company->getKey());
        });
    }

    /**
     * Detach a staff member from the target company without deleting their global User record, enforcing anti-lockout.
     *
     * @throws AuthorizationException
     * @throws DomainException
     */
    public function removeStaff(
        Company $company,
        User $actor,
        User $targetUser,
    ): void {
        $this->assertCanManageStaff($company, $actor);

        DB::transaction(function () use ($company, $targetUser): void {
            $memberships = DB::table('company_user')
                ->where('company_id', $company->getKey())
                ->lockForUpdate()
                ->get();

            $targetMembership = $memberships->firstWhere('user_id', $targetUser->getKey());
            if ($targetMembership === null) {
                throw new DomainException('Pengguna tersebut bukan anggota perusahaan ini.');
            }

            $currentRole = is_string($targetMembership->role)
                ? (CompanyRole::tryFrom($targetMembership->role) ?? CompanyRole::Owner)
                : CompanyRole::Owner;

            if ($currentRole === CompanyRole::Owner) {
                $ownerCount = $memberships->filter(
                    static fn (object $row): bool => (is_string($row->role) ? $row->role : CompanyRole::Owner->value) === CompanyRole::Owner->value,
                )->count();

                if ($ownerCount <= 1) {
                    throw new DomainException('Tidak dapat mengeluarkan satu-satunya Pemilik Usaha tersisa di perusahaan ini.');
                }
            }

            DB::table('company_user')
                ->where('company_id', $company->getKey())
                ->where('user_id', $targetUser->getKey())
                ->delete();

            $targetUser->clearCompanyRoleCache((int) $company->getKey());
        });
    }

    /**
     * Determine whether the target user can safely be detached or demoted without locking out the company's last Owner.
     */
    public function canDemoteOrRemove(Company $company, User $targetUser): bool
    {
        $role = $targetUser->roleForCompany($company);
        if ($role !== CompanyRole::Owner) {
            return true;
        }

        $ownerCount = DB::table('company_user')
            ->where('company_id', $company->getKey())
            ->where('role', CompanyRole::Owner->value)
            ->count();

        return $ownerCount > 1;
    }

    /**
     * Ensure the acting user holds ManageStaff permission for the specified tenant company.
     *
     * @throws AuthorizationException
     */
    private function assertCanManageStaff(Company $company, User $actor): void
    {
        if (! $actor->hasCompanyPermission($company, CompanyPermission::ManageStaff)) {
            throw new AuthorizationException('Hanya Pemilik Usaha yang berhak mengelola staf perusahaan.');
        }
    }
}

