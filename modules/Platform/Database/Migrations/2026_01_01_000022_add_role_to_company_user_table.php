<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Platform\Enums\CompanyRole;

/**
 * Adds an indexed string role column to the company_user pivot table and normalizes existing memberships safely to owner.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('company_user', 'role')) {
            Schema::table('company_user', function (Blueprint $table): void {
                $table->string('role', 32)
                    ->default(CompanyRole::Owner->value)
                    ->index()
                    ->after('role_id');
            });
        }

        $validRoles = array_map(
            static fn (CompanyRole $role): string => $role->value,
            CompanyRole::cases(),
        );

        /** Normalize legacy or null role values safely to owner so existing tenants experience zero regressions. */
        DB::table('company_user')
            ->whereNull('role')
            ->orWhereNotIn('role', $validRoles)
            ->update([
                'role' => CompanyRole::Owner->value,
                'is_owner' => true,
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('company_user', 'role')) {
            Schema::table('company_user', function (Blueprint $table): void {
                $table->dropIndex(['role']);
                $table->dropColumn('role');
            });
        }
    }
};

