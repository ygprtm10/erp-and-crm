<?php

declare(strict_types=1);

namespace Modules\Platform\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\SaasModule;

/**
 * Seeds the 3 Kledo-aligned SaaS add-on modules idempotently and removes obsolete vertical modules.
 */
class SaasModuleSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $modules = [
            [
                'slug' => 'accounting',
                'name' => 'Akuntansi & Laporan Keuangan',
                'monthly_price' => '149000.0000',
                'required_modules' => null,
            ],
            [
                'slug' => 'inventory',
                'name' => 'Inventori & Stok Gudang',
                'monthly_price' => '79000.0000',
                'required_modules' => null,
            ],
            [
                'slug' => 'pos',
                'name' => 'Kasir POS',
                'monthly_price' => '99000.0000',
                'required_modules' => null,
            ],
        ];

        $activeSlugs = [];

        foreach ($modules as $module) {
            $activeSlugs[] = $module['slug'];

            SaasModule::query()->updateOrCreate(
                ['slug' => $module['slug']],
                [
                    'name' => $module['name'],
                    'monthly_price' => $module['monthly_price'],
                    'required_modules' => $module['required_modules'],
                ],
            );
        }

        /** Remove obsolete non-Kledo modules that are no longer referenced by any company entitlement. */
        $legacyModules = SaasModule::query()
            ->whereNotIn('slug', $activeSlugs)
            ->get();

        foreach ($legacyModules as $legacyModule) {
            $isReferenced = CompanyModule::query()
                ->withoutGlobalScope('company')
                ->where('module_id', $legacyModule->getKey())
                ->exists();

            if (! $isReferenced) {
                $legacyModule->delete();
            }
        }
    }
}
