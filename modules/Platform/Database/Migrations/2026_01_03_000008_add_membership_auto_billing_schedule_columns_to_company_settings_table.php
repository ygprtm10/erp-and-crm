<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds tenant-level membership auto-billing schedule time, WhatsApp toggle, and last run timestamp to company_settings.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $hasEnabled = Schema::hasColumn('company_settings', 'membership_auto_billing_enabled');
        $hasDaysBefore = Schema::hasColumn('company_settings', 'membership_renewal_days_before');
        $hasTime = Schema::hasColumn('company_settings', 'membership_auto_billing_time');
        $hasSendWhatsapp = Schema::hasColumn('company_settings', 'membership_auto_billing_send_whatsapp');
        $hasLastRunAt = Schema::hasColumn('company_settings', 'membership_auto_billing_last_run_at');

        Schema::table('company_settings', function (Blueprint $table) use (
            $hasEnabled,
            $hasDaysBefore,
            $hasTime,
            $hasSendWhatsapp,
            $hasLastRunAt,
        ): void {
            if (! $hasEnabled) {
                $table->boolean('membership_auto_billing_enabled')
                    ->default(true)
                    ->after('bpjs_jkk_rate');
            }

            if (! $hasDaysBefore) {
                $table->unsignedSmallInteger('membership_renewal_days_before')
                    ->default(7)
                    ->after('membership_auto_billing_enabled');
            }

            if (! $hasTime) {
                $table->string('membership_auto_billing_time', 5)
                    ->default('07:00')
                    ->after('membership_renewal_days_before');
            }

            if (! $hasSendWhatsapp) {
                $table->boolean('membership_auto_billing_send_whatsapp')
                    ->default(true)
                    ->after('membership_auto_billing_time');
            }

            if (! $hasLastRunAt) {
                $table->timestamp('membership_auto_billing_last_run_at')
                    ->nullable()
                    ->after('membership_auto_billing_send_whatsapp');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $columnsToDrop = array_values(array_filter([
            Schema::hasColumn('company_settings', 'membership_auto_billing_last_run_at')
                ? 'membership_auto_billing_last_run_at'
                : null,
            Schema::hasColumn('company_settings', 'membership_auto_billing_send_whatsapp')
                ? 'membership_auto_billing_send_whatsapp'
                : null,
            Schema::hasColumn('company_settings', 'membership_auto_billing_time')
                ? 'membership_auto_billing_time'
                : null,
        ]));

        if ($columnsToDrop === []) {
            return;
        }

        Schema::table('company_settings', function (Blueprint $table) use ($columnsToDrop): void {
            $table->dropColumn($columnsToDrop);
        });
    }
};
