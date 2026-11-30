<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Accounting\Database\Seeders\AccountingDemoSeeder;
use Modules\Core\Database\Seeders\CoreDemoSeeder;
use Modules\Hris\Database\Seeders\HrisDemoSeeder;
use Modules\Hris\Database\Seeders\TaxMasterSeeder;
use Modules\Iot\Database\Seeders\IotDemoSeeder;
use Modules\Kpi\Database\Seeders\KpiDemoSeeder;
use Modules\Membership\Database\Seeders\MembershipDemoSeeder;
use Modules\Platform\Database\Seeders\SaasBundleSeeder;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Database\Seeders\SuperAdminSeeder;
use Modules\Platform\Database\Seeders\TenantDemoSeeder;
use Modules\Transaction\Database\Seeders\TransactionDemoSeeder;
use Modules\Web\Database\Seeders\WebDemoSeeder;

/**
 * Root database seeder orchestrating global Platform catalogs and local demo tenants.
 */
class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        /** Always seed core Super Admin, SaaS catalogs, and global tax master tables across all environments. */
        $this->call([
            SuperAdminSeeder::class,
            SaasModuleSeeder::class,
            SaasBundleSeeder::class,
            TaxMasterSeeder::class,
        ]);

        /** Seed demo multi-tenant accounts and sample module data strictly in local/testing environments. */
        if (app()->environment(['local', 'testing'])) {
            $this->call([
                TenantDemoSeeder::class,
                CoreDemoSeeder::class,
                AccountingDemoSeeder::class,
                HrisDemoSeeder::class,
                TransactionDemoSeeder::class,
                IotDemoSeeder::class,
                KpiDemoSeeder::class,
                MembershipDemoSeeder::class,
                WebDemoSeeder::class,
            ]);
        }

        /** Seed local-only SaaS owner Midtrans credentials strictly in the local environment when present. */
        if (
            app()->environment('local')
            && class_exists(\Modules\Platform\Database\Seeders\LocalPlatformMidtransSeeder::class)
        ) {
            $this->call([
                \Modules\Platform\Database\Seeders\LocalPlatformMidtransSeeder::class,
            ]);
        }
    }
}
