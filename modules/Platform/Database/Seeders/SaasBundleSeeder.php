<?php

declare(strict_types=1);

namespace Modules\Platform\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasSubscription;

/**
 * Seeds the 3 Kledo-style SaaS subscription bundles (Starter, Pro, Elite) idempotently.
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
                'slug' => 'starter',
                'name' => 'Starter',
                'monthly_price' => '99000.0000',
                'annual_price' => '990000.0000',
                'module_slugs' => [],
            ],
            [
                'slug' => 'pro',
                'name' => 'Pro',
                'monthly_price' => '199000.0000',
                'annual_price' => '1990000.0000',
                'module_slugs' => ['accounting', 'inventory'],
            ],
            [
                'slug' => 'elite',
                'name' => 'Elite',
                'monthly_price' => '279000.0000',
                'annual_price' => '2790000.0000',
                'module_slugs' => ['accounting', 'inventory', 'pos'],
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

        /** Clean up or deactivate legacy bundle slugs outside Starter, Pro, and Elite. */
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
