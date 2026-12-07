<?php

declare(strict_types=1);

namespace Modules\Platform\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\SaasModule;

/**
 * Seeds the 3 Kledo-aligned SaaS add-on modules with bilingual metadata idempotently and removes obsolete vertical modules.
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
                'name_en' => 'Accounting & Financial Reports',
                'description_id' => 'Jurnal otomatis double-entry, Kas & Bank, Laba Rugi per Divisi, Neraca, dan ekspor Excel/PDF.',
                'description_en' => 'Automated double-entry journals, Cash & Bank, Divisional P&L, Balance Sheet, and Excel/PDF exports.',
                'monthly_price' => '149000.0000',
                'yearly_price' => null,
                'required_modules' => null,
                'sort_order' => 1,
                'is_active' => true,
                'show_on_landing' => true,
            ],
            [
                'slug' => 'inventory',
                'name' => 'Inventori & Stok Gudang',
                'name_en' => 'Multi-Warehouse Inventory',
                'description_id' => 'Kontrol stok multi-gudang real-time, kartu stok, Stock Opname, dan penyesuaian persediaan.',
                'description_en' => 'Real-time multi-warehouse stock control, stock movement cards, Stock Opname, and adjustments.',
                'monthly_price' => '79000.0000',
                'yearly_price' => null,
                'required_modules' => null,
                'sort_order' => 2,
                'is_active' => true,
                'show_on_landing' => true,
            ],
            [
                'slug' => 'pos',
                'name' => 'Kasir POS',
                'name_en' => 'POS Cashier',
                'description_id' => 'Layar Kasir POS layar penuh /pos, manajemen shift kasir, cetak struk termal, dan pembayaran QRIS/Midtrans.',
                'description_en' => 'Full-screen /pos cashier workspace, shift reconciliation, thermal receipts, and QRIS/Midtrans checkout.',
                'monthly_price' => '99000.0000',
                'yearly_price' => null,
                'required_modules' => null,
                'sort_order' => 3,
                'is_active' => true,
                'show_on_landing' => true,
            ],
        ];

        $activeSlugs = [];

        foreach ($modules as $module) {
            $activeSlugs[] = $module['slug'];

            SaasModule::query()->updateOrCreate(
                ['slug' => $module['slug']],
                [
                    'name' => $module['name'],
                    'name_en' => $module['name_en'],
                    'description_id' => $module['description_id'],
                    'description_en' => $module['description_en'],
                    'monthly_price' => $module['monthly_price'],
                    'yearly_price' => $module['yearly_price'],
                    'required_modules' => $module['required_modules'],
                    'sort_order' => $module['sort_order'],
                    'is_active' => $module['is_active'],
                    'show_on_landing' => $module['show_on_landing'],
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
