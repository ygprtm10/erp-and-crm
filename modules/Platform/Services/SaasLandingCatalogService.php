<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use Illuminate\Support\Facades\Schema;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;

/**
 * Formats dynamic SaaS bundles, add-on modules, and core Kledo-aligned capabilities for the public landing page.
 */
class SaasLandingCatalogService
{
    /**
     * Return pre-formatted landing page data strictly ready for zero-PHP Blade rendering.
     *
     * @return array{
     *     domains: list<array{code: string, title: string, summary: string}>,
     *     bundles: list<array{
     *         slug: string,
     *         name: string,
     *         formatted_monthly_price: string,
     *         formatted_annual_price: string,
     *         included_modules: list<string>,
     *         is_featured: bool
     *     }>,
     *     modules: list<array{
     *         slug: string,
     *         name: string,
     *         formatted_monthly_price: string,
     *         dependency_label: string
     *     }>
     * }
     */
    public function getLandingData(): array
    {
        if (! Schema::hasTable('saas_modules')) {
            return [
                'domains' => $this->buildDomainSummaries(),
                'bundles' => [],
                'modules' => [],
            ];
        }

        $allModules = SaasModule::query()
            ->orderBy('monthly_price')
            ->orderBy('name')
            ->get();

        $moduleNamesById = $allModules->pluck('name', 'id');
        $moduleNamesBySlug = $allModules->pluck('name', 'slug');

        $bundles = Schema::hasTable('saas_bundles')
            ? SaasBundle::query()
                ->where('is_active', true)
                ->orderBy('monthly_price')
                ->get()
                ->map(function (SaasBundle $bundle) use ($moduleNamesById): array {
                    $moduleIds = is_array($bundle->module_ids) ? $bundle->module_ids : [];
                    $includedModules = array_values(array_filter(array_map(
                        static fn (mixed $id): ?string => $moduleNamesById->get((int) $id),
                        $moduleIds,
                    )));

                    return [
                        'slug' => $bundle->slug,
                        'name' => $bundle->name,
                        'formatted_monthly_price' => $this->formatRupiah((string) $bundle->monthly_price),
                        'formatted_annual_price' => $this->formatRupiah((string) $bundle->annual_price),
                        'included_modules' => $includedModules,
                        'is_featured' => $bundle->slug === 'elite',
                    ];
                })
                ->values()
                ->all()
            : [];

        $modules = $allModules
            ->map(function (SaasModule $module) use ($moduleNamesBySlug): array {
                $requiredSlugs = is_array($module->required_modules) ? $module->required_modules : [];
                $requiredNames = array_map(
                    static fn (string $slug): string => (string) ($moduleNamesBySlug->get($slug) ?? $slug),
                    $requiredSlugs,
                );

                return [
                    'slug' => $module->slug,
                    'name' => $module->name,
                    'formatted_monthly_price' => $this->formatRupiah((string) $module->monthly_price),
                    'dependency_label' => $requiredNames !== []
                        ? 'Membutuhkan: '.implode(', ', $requiredNames)
                        : 'Modul mandiri (add-on)',
                ];
            })
            ->values()
            ->all();

        return [
            'domains' => $this->buildDomainSummaries(),
            'bundles' => $bundles,
            'modules' => $modules,
        ];
    }

    /**
     * Return concise summaries of the 4 core accounting, billing, inventory, and POS capabilities.
     *
     * @return list<array{code: string, title: string, summary: string}>
     */
    private function buildDomainSummaries(): array
    {
        return [
            [
                'code' => '01 / PENAGIHAN & PEMBAYARAN',
                'title' => 'Tagihan Penjualan & Portal Bayar Publik',
                'summary' => 'Terbitkan tagihan barang maupun jasa desimal dengan tautan bayar /pay resmi, dukungan Midtrans BYOG mandiri, transfer bank, QRIS statis, dan notifikasi WhatsApp Fonnte.',
            ],
            [
                'code' => '02 / AKUNTANSI & LAPORAN',
                'title' => 'Pembukuan Double-Entry Otomatis',
                'summary' => 'Daftar akun (COA), pencatatan biaya operasional, jurnal otomatis dari setiap pelunasan penjualan & HPP, serta laporan Laba Rugi, Neraca, dan Neraca Saldo siap ekspor.',
            ],
            [
                'code' => '03 / PRODUK & INVENTORI',
                'title' => 'Stok Multi-Gudang & Katalog Produk',
                'summary' => 'Kelola produk barang berstok maupun jasa non-stok, kategori, cabang & gudang, voucher promo, serta pemotongan stok otomatis saat transaksi lunas.',
            ],
            [
                'code' => '04 / KASIR POS',
                'title' => 'Kasir Layar Penuh & Shift Kasir',
                'summary' => 'Panel kasir dedicated /pos layar penuh dengan manajemen buka/tutup shift kasir, pembayaran tunai maupun Direct-to-Channel Midtrans Snap, serta sinkronisasi status aktif.',
            ],
        ];
    }

    /**
     * Format a decimal string as an IDR currency display label.
     */
    private function formatRupiah(string $amount): string
    {
        return 'Rp '.number_format((float) $amount, 0, ',', '.');
    }
}
