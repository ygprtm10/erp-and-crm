<?php

declare(strict_types=1);

namespace Modules\Platform\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasSubscription;

/**
 * Seeds the 3 Kledo-style SaaS subscription bundles (Starter, Pro, Elite) with bilingual copy and centralized feature highlights.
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
                'name_en' => 'Starter',
                'description_id' => 'Cocok untuk usaha rintisan & jasa yang mulai menata penagihan, pembelian, dan manajemen staf.',
                'description_en' => 'Ideal for solo entrepreneurs & service businesses starting structured invoicing and team access.',
                'monthly_price' => '99000.0000',
                'annual_price' => '990000.0000',
                'yearly_price' => '990000.0000',
                'is_popular' => false,
                'badge_label_id' => null,
                'badge_label_en' => null,
                'sort_order' => 1,
                'module_slugs' => [],
                'feature_highlights' => [
                    [
                        'label_id' => 'Penjualan, Penawaran & Link Pembayaran /pay (BYOG)',
                        'label_en' => 'Sales Quotes, Invoices & /pay Payment Portal (BYOG)',
                        'included' => true,
                    ],
                    [
                        'label_id' => 'Pembelian (PO/AP) & Manajemen Kontak CRM',
                        'label_en' => 'Purchasing (PO/AP) & CRM Contact Management',
                        'included' => true,
                    ],
                    [
                        'label_id' => 'Manajemen Staf & Hak Akses RBAC',
                        'label_en' => 'Staff Management & Role-Based Access (RBAC)',
                        'included' => true,
                    ],
                    [
                        'label_id' => 'Akuntansi Double-Entry & Laporan Keuangan',
                        'label_en' => 'Double-Entry Accounting & Financial Statements',
                        'included' => false,
                    ],
                    [
                        'label_id' => 'Stok Multi-Gudang & Stock Opname',
                        'label_en' => 'Multi-Warehouse Stock & Stock Opname',
                        'included' => false,
                    ],
                    [
                        'label_id' => 'Kasir POS Layar Penuh (/pos) & Shift Kasir',
                        'label_en' => 'Full-Screen POS Cashier (/pos) & Shift Tracking',
                        'included' => false,
                    ],
                ],
            ],
            [
                'slug' => 'pro',
                'name' => 'Pro',
                'name_en' => 'Pro',
                'description_id' => 'Lengkap dengan akuntansi double-entry otomatis, stok multi-gudang, pembelian, dan Laba Rugi per divisi.',
                'description_en' => 'Complete double-entry accounting, multi-warehouse inventory, purchasing, and divisional Profit & Loss.',
                'monthly_price' => '199000.0000',
                'annual_price' => '1990000.0000',
                'yearly_price' => '1990000.0000',
                'is_popular' => true,
                'badge_label_id' => 'Paling Populer',
                'badge_label_en' => 'Most Popular',
                'sort_order' => 2,
                'module_slugs' => ['accounting', 'inventory'],
                'feature_highlights' => [
                    [
                        'label_id' => 'Penjualan, Penawaran & Link Pembayaran /pay (BYOG)',
                        'label_en' => 'Sales Quotes, Invoices & /pay Payment Portal (BYOG)',
                        'included' => true,
                    ],
                    [
                        'label_id' => 'Pembelian (PO/AP) & Manajemen Kontak CRM',
                        'label_en' => 'Purchasing (PO/AP) & CRM Contact Management',
                        'included' => true,
                    ],
                    [
                        'label_id' => 'Manajemen Staf & Hak Akses RBAC',
                        'label_en' => 'Staff Management & Role-Based Access (RBAC)',
                        'included' => true,
                    ],
                    [
                        'label_id' => 'Akuntansi Double-Entry & Laporan Keuangan',
                        'label_en' => 'Double-Entry Accounting & Financial Statements',
                        'included' => true,
                    ],
                    [
                        'label_id' => 'Stok Multi-Gudang & Stock Opname',
                        'label_en' => 'Multi-Warehouse Stock & Stock Opname',
                        'included' => true,
                    ],
                    [
                        'label_id' => 'Kasir POS Layar Penuh (/pos) & Shift Kasir',
                        'label_en' => 'Full-Screen POS Cashier (/pos) & Shift Tracking',
                        'included' => false,
                    ],
                ],
            ],
            [
                'slug' => 'elite',
                'name' => 'Elite',
                'name_en' => 'Elite',
                'description_id' => 'Solusi all-in-one terlengkap mencakup Akuntansi, Inventori Gudang, dan aplikasi Kasir POS layar penuh.',
                'description_en' => 'Complete all-in-one business suite including Accounting, Multi-Warehouse Inventory, and full-screen POS Cashier.',
                'monthly_price' => '279000.0000',
                'annual_price' => '2790000.0000',
                'yearly_price' => '2790000.0000',
                'is_popular' => false,
                'badge_label_id' => 'All-in-One',
                'badge_label_en' => 'All-in-One',
                'sort_order' => 3,
                'module_slugs' => ['accounting', 'inventory', 'pos'],
                'feature_highlights' => [
                    [
                        'label_id' => 'Penjualan, Penawaran & Link Pembayaran /pay (BYOG)',
                        'label_en' => 'Sales Quotes, Invoices & /pay Payment Portal (BYOG)',
                        'included' => true,
                    ],
                    [
                        'label_id' => 'Pembelian (PO/AP) & Manajemen Kontak CRM',
                        'label_en' => 'Purchasing (PO/AP) & CRM Contact Management',
                        'included' => true,
                    ],
                    [
                        'label_id' => 'Manajemen Staf & Hak Akses RBAC',
                        'label_en' => 'Staff Management & Role-Based Access (RBAC)',
                        'included' => true,
                    ],
                    [
                        'label_id' => 'Akuntansi Double-Entry & Laporan Keuangan',
                        'label_en' => 'Double-Entry Accounting & Financial Statements',
                        'included' => true,
                    ],
                    [
                        'label_id' => 'Stok Multi-Gudang & Stock Opname',
                        'label_en' => 'Multi-Warehouse Stock & Stock Opname',
                        'included' => true,
                    ],
                    [
                        'label_id' => 'Kasir POS Layar Penuh (/pos) & Shift Kasir',
                        'label_en' => 'Full-Screen POS Cashier (/pos) & Shift Tracking',
                        'included' => true,
                    ],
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
                    'name_en' => $bundle['name_en'],
                    'description_id' => $bundle['description_id'],
                    'description_en' => $bundle['description_en'],
                    'monthly_price' => $bundle['monthly_price'],
                    'annual_price' => $bundle['annual_price'],
                    'yearly_price' => $bundle['yearly_price'],
                    'is_popular' => $bundle['is_popular'],
                    'badge_label_id' => $bundle['badge_label_id'],
                    'badge_label_en' => $bundle['badge_label_en'],
                    'feature_highlights' => $bundle['feature_highlights'],
                    'sort_order' => $bundle['sort_order'],
                    'module_ids' => $resolvedModuleIds,
                    'is_active' => true,
                    'show_on_landing' => true,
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
