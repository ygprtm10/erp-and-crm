<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Idempotently adds trial tracking, module activation flags, and company profile/onboarding columns.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        /** Add indexed trial_ends_at timestamp to companies when absent. */
        if (! Schema::hasColumn('companies', 'trial_ends_at')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->timestamp('trial_ends_at')->nullable()->after('is_active')->index();
            });
        }

        /** Add is_trial, is_active, and indexed expires_at safeguards to company_modules when absent. */
        $missingIsTrial = ! Schema::hasColumn('company_modules', 'is_trial');
        $missingIsActive = ! Schema::hasColumn('company_modules', 'is_active');
        $missingExpiresAt = ! Schema::hasColumn('company_modules', 'expires_at');

        if ($missingIsTrial || $missingIsActive || $missingExpiresAt) {
            Schema::table('company_modules', function (Blueprint $table) use ($missingIsTrial, $missingIsActive, $missingExpiresAt): void {
                if ($missingIsActive) {
                    $table->boolean('is_active')->default(true)->after('status')->index();
                }

                if ($missingIsTrial) {
                    $table->boolean('is_trial')->default(false)->after('is_active')->index();
                }

                if ($missingExpiresAt) {
                    $table->timestamp('expires_at')->nullable()->after('is_trial')->index();
                }
            });
        }

        /** Add optional business contact profile and onboarding dismissal timestamp to company_settings. */
        $missingPhone = ! Schema::hasColumn('company_settings', 'phone');
        $missingAddress = ! Schema::hasColumn('company_settings', 'address');
        $missingOnboardingDismissedAt = ! Schema::hasColumn('company_settings', 'onboarding_dismissed_at');

        if ($missingPhone || $missingAddress || $missingOnboardingDismissedAt) {
            Schema::table('company_settings', function (Blueprint $table) use ($missingPhone, $missingAddress, $missingOnboardingDismissedAt): void {
                if ($missingPhone) {
                    $table->string('phone', 32)->nullable()->after('timezone');
                }

                if ($missingAddress) {
                    $table->text('address')->nullable()->after('phone');
                }

                if ($missingOnboardingDismissedAt) {
                    $table->timestamp('onboarding_dismissed_at')->nullable()->after('default_pos_tag_id');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('companies', 'trial_ends_at')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->dropIndex(['trial_ends_at']);
                $table->dropColumn('trial_ends_at');
            });
        }

        if (Schema::hasColumn('company_modules', 'is_trial') || Schema::hasColumn('company_modules', 'is_active')) {
            Schema::table('company_modules', function (Blueprint $table): void {
                if (Schema::hasColumn('company_modules', 'is_trial')) {
                    $table->dropIndex(['is_trial']);
                    $table->dropColumn('is_trial');
                }

                if (Schema::hasColumn('company_modules', 'is_active')) {
                    $table->dropIndex(['is_active']);
                    $table->dropColumn('is_active');
                }
            });
        }

        $dropSettingColumns = array_values(array_filter(
            ['phone', 'address', 'onboarding_dismissed_at'],
            static fn (string $column): bool => Schema::hasColumn('company_settings', $column),
        ));

        if ($dropSettingColumns !== []) {
            Schema::table('company_settings', function (Blueprint $table) use ($dropSettingColumns): void {
                $table->dropColumn($dropSettingColumns);
            });
        }
    }
};

