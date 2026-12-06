<?php

declare(strict_types=1);

namespace Modules\Platform\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasSubscription;

/**
 * Seeds the 10 curated industry subscription bundles idempotently referencing saas_modules.
 */
class SaasBundleSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        /** Ensure module catalog exists if this seeder is executed standalone. */
        if (SaasModule::query()->count() === 0) {
            $this->call(SaasModuleSeeder::class);
        }

        $moduleIdsBySlug = SaasModule::query()->pluck('id', 'slug');

        $bundles = [
            [
                'slug' => 'paket-warung-retail',
                'name' => 'Paket Warung & Retail',
                'monthly_price' => '199000.0000',
                'annual_price' => '1990000.0000',
                'module_slugs' => ['pos', 'inventory', 'accounting'],
            ],
            [
                'slug' => 'paket-kafe-fnb',
                'name' => 'Paket Kafe & F&B',
                'monthly_price' => '399000.0000',
                'annual_price' => '3990000.0000',
                'module_slugs' => ['pos', 'qr_order', 'inventory', 'accounting', 'web', 'hris'],
            ],
            [
                'slug' => 'paket-laundry',
                'name' => 'Paket Laundry',
                'monthly_price' => '329000.0000',
                'annual_price' => '3290000.0000',
                'module_slugs' => ['laundry', 'pos', 'accounting', 'web'],
            ],
            [
                'slug' => 'paket-gym-fitness',
                'name' => 'Paket Gym & Fitness',
                'monthly_price' => '249000.0000',
                'annual_price' => '2490000.0000',
                'module_slugs' => ['membership', 'accounting', 'web'],
            ],
            [
                'slug' => 'paket-kost-properti',
                'name' => 'Paket Kost & Properti',
                'monthly_price' => '249000.0000',
                'annual_price' => '2490000.0000',
                'module_slugs' => ['membership', 'accounting', 'web'],
            ],
            [
                'slug' => 'paket-bimbel-kursus',
                'name' => 'Paket Bimbel & Kursus',
                'monthly_price' => '449000.0000',
                'annual_price' => '4490000.0000',
                'module_slugs' => ['membership', 'hris', 'kpi', 'accounting', 'web'],
            ],
            [
                'slug' => 'paket-kantoran-hris',
                'name' => 'Paket Kantoran & HRIS',
                'monthly_price' => '399000.0000',
                'annual_price' => '3990000.0000',
                'module_slugs' => ['hris', 'iot', 'kpi', 'accounting'],
            ],
            [
                'slug' => 'paket-jasa-agensi',
                'name' => 'Paket Jasa & Agensi',
                'monthly_price' => '349000.0000',
                'annual_price' => '3490000.0000',
                'module_slugs' => ['inventory', 'accounting', 'web', 'hris', 'kpi'],
            ],
            [
                'slug' => 'paket-salon-barbershop',
                'name' => 'Paket Salon & Barbershop',
                'monthly_price' => '499000.0000',
                'annual_price' => '4990000.0000',
                'module_slugs' => ['pos', 'inventory', 'membership', 'hris', 'kpi', 'accounting', 'web'],
            ],
            [
                'slug' => 'paket-all-in-one',
                'name' => 'Paket All-in-One',
                'monthly_price' => '699000.0000',
                'annual_price' => '6990000.0000',
                'module_slugs' => [
                    'accounting',
                    'inventory',
                    'pos',
                    'qr_order',
                    'hris',
                    'kpi',
                    'iot',
                    'membership',
                    'laundry',
                    'web',
                ],
            ],
        ];

        $activeSlugs = [];

        foreach ($bundles as $bundle) {
            $activeSlugs[] = $bundle['slug'];

            $resolvedModuleIds = collect($bundle['module_slugs'])
                ->map(static fn (string $slug): ?int => $moduleIdsBySlug->get($slug))
                ->filter()
                ->values()
                ->all();

            SaasBundle::query()->updateOrCreate(
                ['slug' => $bundle['slug']],
                [
                    'name' => $bundle['name'],
                    'monthly_price' => $bundle['monthly_price'],
                    'annual_price' => $bundle['annual_price'],
                    'module_ids' => $resolvedModuleIds,
                    'is_active' => true,
                ],
            );
        }

        /** Clean up or deactivate legacy bundle slugs that are not part of the curated 10-industry catalog. */
        $legacyBundles = SaasBundle::query()
            ->whereNotIn('slug', $activeSlugs)
            ->get();

        foreach ($legacyBundles as $legacyBundle) {
            $isReferenced = SaasSubscription::query()
                ->withoutGlobalScope('company')
                ->where('bundle_id', $legacyBundle->getKey())
                ->exists();

            if ($isReferenced) {
                $legacyBundle->update(['is_active' => false]);
            } else {
                $legacyBundle->delete();
            }
        }
    }
}
