<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Accounting\Database\Seeders\AccountingDemoSeeder;
use Modules\Core\Database\Seeders\CoreDemoSeeder;
use Modules\Platform\Database\Seeders\DemoSubscriptionHistorySeeder;
use Modules\Platform\Database\Seeders\LandingCmsSeeder;
use Modules\Platform\Database\Seeders\SaasBundleSeeder;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Database\Seeders\SaasPromoCodeSeeder;
use Modules\Platform\Database\Seeders\SuperAdminSeeder;
use Modules\Platform\Database\Seeders\TenantDemoSeeder;
use Modules\Transaction\Database\Seeders\TransactionDemoSeeder;

/**
 * Root database seeder orchestrating global Platform catalogs and local Kledo-aligned demo tenants.
 */
class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        /** Always seed core Super Admin, public CMS defaults, and SaaS module/bundle catalogs across all environments. */
        $this->call([
            SuperAdminSeeder::class,
            SaasModuleSeeder::class,
            SaasBundleSeeder::class,
            SaasPromoCodeSeeder::class,
            LandingCmsSeeder::class,
        ]);

        /** Seed demo multi-tenant accounts and sample module data strictly in local/testing environments. */
        if (app()->environment(['local', 'testing'])) {
            $this->call([
                TenantDemoSeeder::class,
                CoreDemoSeeder::class,
                AccountingDemoSeeder::class,
                TransactionDemoSeeder::class,
            ]);
        }

        /** Seed local-only historical subscription revenue and SaaS owner Midtrans credentials strictly in local environment. */
        if (app()->environment('local')) {
            $this->call([
                DemoSubscriptionHistorySeeder::class,
            ]);

            if (class_exists(\Modules\Platform\Database\Seeders\LocalPlatformMidtransSeeder::class)) {
                $this->call([
                    \Modules\Platform\Database\Seeders\LocalPlatformMidtransSeeder::class,
                ]);
            }
        }
    }
}
