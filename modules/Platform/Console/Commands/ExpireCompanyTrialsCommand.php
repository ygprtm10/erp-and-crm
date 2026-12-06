<?php

declare(strict_types=1);

namespace Modules\Platform\Console\Commands;

use Illuminate\Console\Command;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Models\CompanyModule;

/**
 * Marks expired trial company_modules entitlements inactive so /backoffice statistics remain synchronized.
 */
class ExpireCompanyTrialsCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'saas:expire-trials';

    /**
     * The console command description.
     */
    protected $description = 'Deactivate expired trial module entitlements without touching paid non-trial subscriptions.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $now = now();

        /** Update only expired trial entitlements while strictly preserving paid non-trial modules. */
        $updatedCount = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('is_trial', true)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->where(static function ($query): void {
                $query->where('is_active', true)
                    ->orWhere('status', '!=', CompanyModuleStatus::Expired->value);
            })
            ->update([
                'is_active' => false,
                'status' => CompanyModuleStatus::Expired->value,
                'updated_at' => $now,
            ]);

        $this->info("Expired {$updatedCount} trial module entitlement(s).");

        return self::SUCCESS;
    }
}

