<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use Illuminate\Support\Facades\Schema;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;

/**
 * Formats dynamic SaaS bundles, add-on modules, and 9 domain capabilities for the public landing page.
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
                        'is_featured' => $bundle->slug === 'paket-all-in-one',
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
     * Return concise summaries of all 9 integrated ERP & CRM business domains.
     *
     * @return list<array{code: string, title: string, summary: string}>
     */
    private function buildDomainSummaries(): array
    {
        return [
            [
                'code' => '01 / PLATFORM',
                'title' => 'Multi-Tenancy & BYOG Payments',
                'summary' => 'Isolasi data per perusahaan, langganan modular fleksibel, serta pembayaran pelanggan langsung via Midtrans BYOG atau transfer manual & QRIS statis.',
            ],
            [
                'code' => '02 / CORE & CRM',
                'title' => 'Master Produk, Cabang & Stok',
                'summary' => 'Manajemen multi-cabang, varian produk, diskon, voucher, mutasi stok real-time, serta riwayat kontak pelanggan dan vendor.',
            ],
            [
                'code' => '03 / TRANSAKSI',
                'title' => 'POS Kasir & Unified Orders',
                'summary' => 'Satu mesin transaksi untuk kasir POS, shift kasir, invoice B2B, verifikasi bukti transfer manual, dan pencatatan log audit terpadu.',
            ],
            [
                'code' => '04 / AKUNTANSI',
                'title' => 'Pembukuan Double-Entry Otomatis',
                'summary' => 'Jurnal otomatis dari penjualan, HPP, biaya operasional, dan payroll langsung ke kas/bank tenant dengan laporan Neraca serta Laba Rugi.',
            ],
            [
                'code' => '05 / HRIS & PAYROLL',
                'title' => 'Karyawan, Absensi & PPh 21',
                'summary' => 'Data pegawai, shift kerja, pengajuan cuti, perhitungan gaji, BPJS, serta opsi pajak PPh 21 TER dan Pasal 17.',
            ],
            [
                'code' => '06 / IOT ESP32',
                'title' => 'Perangkat Absensi & Tap Kartu',
                'summary' => 'Integrasi hardware ESP32 RFID/sidik jari dengan token autentikasi perangkat dan sinkronisasi log tap offline.',
            ],
            [
                'code' => '07 / KPI',
                'title' => 'Evaluasi Kinerja & Bonus Otomatis',
                'summary' => 'Penarikan data otomatis dari omzet penjualan, kedisiplinan absensi, dan penyelesaian order untuk kalkulasi bonus payroll.',
            ],
            [
                'code' => '08 / MEMBERSHIP',
                'title' => 'Paket Gym & Deposit Laundry',
                'summary' => 'Langganan berbasis durasi maupun kuota visit/kg, fitur freeze keanggotaan, dan validasi check-in QR member.',
            ],
            [
                'code' => '09 / WEB & KDS',
                'title' => 'Etalase Publik, QR Order & Laundry',
                'summary' => 'Website katalog bisnis, pemesanan QR meja terhubung ke Layar Dapur (KDS), serta pelacakan status cucian publik.',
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

