<?php

declare(strict_types=1);

namespace Modules\Web\Database\Seeders;

use App\Models\Company;
use Illuminate\Database\Seeder;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\PosTableStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\PosTable;
use Modules\Web\Enums\WebAccentColor;
use Modules\Web\Models\WebBanner;
use Modules\Web\Models\WebSite;
use Modules\Web\Services\LaundryOperationsService;
use Modules\Web\Services\QrOrderService;

/**
 * Idempotently seeds Web storefronts, active QR table orders, and Laundry workflows strictly for module-enabled tenants.
 */
class WebDemoSeeder extends Seeder
{
    /**
     * Run the database seeds strictly in local and testing environments.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $qrOrderService = app(QrOrderService::class);
        $laundryService = app(LaundryOperationsService::class);

        $this->ensureNonWebTenantsUnpublished();
        $this->seedWebStorefronts();
        $this->seedQrOrderTenants($qrOrderService);
        $this->seedLaundryTenants($laundryService);
    }

    /**
     * Ensure Toko Maju and PT Sinergi Karya never expose published web storefronts.
     */
    private function ensureNonWebTenantsUnpublished(): void
    {
        $nonWebIds = Company::query()
            ->whereIn('slug', ['toko-maju', 'sinergi-karya'])
            ->pluck('id')
            ->all();

        if ($nonWebIds !== []) {
            WebSite::query()
                ->withoutGlobalScope('company')
                ->whereIn('company_id', $nonWebIds)
                ->delete();
        }
    }

    /**
     * Seed published web_sites profiles, active banners, and web-visible products for all 8 web-enabled tenants.
     */
    private function seedWebStorefronts(): void
    {
        foreach ($this->storefrontProfiles() as $slug => $profile) {
            $company = Company::query()->where('slug', $slug)->first();

            if (! $company instanceof Company || ! $company->hasActiveModule('web')) {
                continue;
            }

            $companyId = (int) $company->getKey();

            /** Ensure catalog products for web-enabled tenants are marked visible on storefront. */
            Product::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->update(['show_on_web' => true]);

            WebSite::query()
                ->withoutGlobalScope('company')
                ->updateOrCreate(
                    ['company_id' => $companyId],
                    [
                        'site_title' => $profile['site_title'],
                        'tagline' => $profile['tagline'],
                        'about_text' => $profile['about_text'],
                        'accent_color' => $profile['accent_color'],
                        'whatsapp_number' => $profile['whatsapp_number'],
                        'instagram_url' => $profile['instagram_url'],
                        'address_display' => $profile['address_display'],
                        'opening_hours' => $profile['opening_hours'],
                        'meta_description' => $profile['meta_description'],
                        'is_published' => true,
                        'enable_online_order' => true,
                        'enable_whatsapp_inquiry' => true,
                    ],
                );

            foreach ($profile['banners'] as $banner) {
                WebBanner::query()
                    ->withoutGlobalScope('company')
                    ->updateOrCreate(
                        [
                            'company_id' => $companyId,
                            'title' => $banner['title'],
                        ],
                        [
                            'subtitle' => $banner['subtitle'],
                            'cta_label' => $banner['cta_label'],
                            'cta_url' => $banner['cta_url'],
                            'sort_order' => $banner['sort_order'],
                            'is_active' => true,
                        ],
                    );
            }
        }
    }

    /**
     * Seed queued table QR self-orders for Kopi Nusantara and Nusantara Group when qr_order and pos are active.
     */
    private function seedQrOrderTenants(QrOrderService $qrOrderService): void
    {
        $targets = [
            'kopi-nusantara' => [
                'qr_token' => 'qr_demo_kopi_meja_01',
                'variant_sku' => 'MENU-KOPI-SUSU',
                'notes' => 'Less ice',
                'customer_name' => 'Tamu Meja 01 Kopi Nusantara',
            ],
            'nusantara-group' => [
                'qr_token' => 'qr_demo_nusantara_meja_01',
                'variant_sku' => 'ENT-MENU-LATTE',
                'notes' => 'Extra shot',
                'customer_name' => 'Tamu Meja 01 Nusantara Group',
            ],
        ];

        foreach ($targets as $slug => $config) {
            $company = Company::query()->where('slug', $slug)->first();

            if (
                ! $company instanceof Company
                || ! $company->hasActiveModule('qr_order')
                || ! $company->hasActiveModule('pos')
            ) {
                continue;
            }

            $companyId = (int) $company->getKey();
            $branch = $this->resolveMainBranch($companyId);

            if (! $branch instanceof Branch) {
                continue;
            }

            $table = PosTable::query()
                ->withoutGlobalScope('company')
                ->updateOrCreate(
                    [
                        'company_id' => $companyId,
                        'branch_id' => $branch->getKey(),
                        'table_number' => 'MEJA-01',
                    ],
                    [
                        'qr_token' => $config['qr_token'],
                        'capacity' => 4,
                        'status' => PosTableStatus::Available,
                    ],
                );

            $existingQrOrder = Order::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('pos_table_id', $table->getKey())
                ->where('channel', OrderChannel::QrOrder->value)
                ->exists();

            if ($existingQrOrder) {
                if ($table->status !== PosTableStatus::Occupied) {
                    $table->update(['status' => PosTableStatus::Occupied]);
                }

                continue;
            }

            $menuVariant = ProductVariant::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('sku', $config['variant_sku'])
                ->first();

            if (! $menuVariant instanceof ProductVariant) {
                continue;
            }

            $qrOrderService->submitTableOrder(
                table: $table,
                items: [
                    [
                        'product_variant_id' => (int) $menuVariant->getKey(),
                        'qty' => '2.00',
                        'notes' => $config['notes'],
                    ],
                ],
                customerName: $config['customer_name'],
                notes: "Demo QR Order KDS untuk {$company->name}",
            );
        }
    }

    /**
     * Seed default laundry stages and one active kiloan laundry order (3.50 kg, RAK-A2) for laundry-enabled tenants.
     */
    private function seedLaundryTenants(LaundryOperationsService $laundryService): void
    {
        $targets = [
            'kilat-laundry' => 'LND-CUCI-KOMPLIT',
            'nusantara-group' => 'ENT-LND-EXP',
        ];

        foreach ($targets as $slug => $variantSku) {
            $company = Company::query()->where('slug', $slug)->first();

            if (! $company instanceof Company || ! $company->hasActiveModule('laundry')) {
                continue;
            }

            $companyId = (int) $company->getKey();
            $laundryService->seedDefaultStages($company);

            $existingLaundryOrder = Order::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('channel', OrderChannel::Laundry->value)
                ->exists();

            if ($existingLaundryOrder) {
                continue;
            }

            $branch = $this->resolveMainBranch($companyId);
            $customer = Contact::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('is_customer', true)
                ->orderBy('id')
                ->first();
            $laundryVariant = ProductVariant::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->where('sku', $variantSku)
                ->first();

            if (! $branch instanceof Branch || ! $customer instanceof Contact || ! $laundryVariant instanceof ProductVariant) {
                continue;
            }

            $order = $laundryService->createLaundryOrder(
                company: $company,
                branchId: (int) $branch->getKey(),
                contactId: (int) $customer->getKey(),
                items: [
                    [
                        'product_variant_id' => (int) $laundryVariant->getKey(),
                        'qty' => '3.50',
                        'notes' => 'Pisahkan pakaian putih',
                    ],
                ],
                estimatedReadyAt: now()->addDays(2),
                notes: "Demo order laundry kiloan {$company->name}",
                payNow: false,
            );

            $laundryService->advanceLaundryStage(
                order: $order,
                stageName: 'WASHING',
                rackLocation: 'RAK-A2',
                notes: 'Masuk mesin cuci #2 dan ditempatkan di RAK-A2',
            );
        }
    }

    /**
     * Resolve the main branch for the given company ID.
     */
    private function resolveMainBranchIdOrNull(int $companyId): ?int
    {
        return Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->orderByDesc('is_main')
            ->orderBy('id')
            ->value('id');
    }

    /**
     * Resolve the main branch model for the given company ID.
     */
    private function resolveMainBranch(int $companyId): ?Branch
    {
        return Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->orderByDesc('is_main')
            ->orderBy('id')
            ->first();
    }

    /**
     * Return published storefront branding and promotional banner definitions for all 8 web-enabled tenants.
     *
     * @return array<string, array<string, mixed>>
     */
    private function storefrontProfiles(): array
    {
        return [
            'gym-sehat' => [
                'site_title' => 'Gym Sehat Fitness Club',
                'tagline' => 'Latihan Terarah, Peralatan Lengkap & Paket Fleksibel',
                'about_text' => 'Gym Sehat menghadirkan studio kebugaran modern dengan sistem check-in QR instan dan paket durasi maupun kuota kunjungan.',
                'accent_color' => WebAccentColor::Emerald,
                'whatsapp_number' => '6281200000002',
                'instagram_url' => 'https://instagram.com/gymsehat.id',
                'address_display' => 'Jl. Kemang Raya No. 25, Jakarta Selatan',
                'opening_hours' => 'Senin - Minggu, 06:00 - 22:00 WIB',
                'meta_description' => 'Daftar paket membership Gym Sehat secara online dan mulai latihan hari ini.',
                'banners' => [
                    [
                        'title' => 'Membership Bulanan All-Access',
                        'subtitle' => 'Bebas akses area beban, kardio, dan kelas harian selama 30 hari.',
                        'cta_label' => 'Pilih Paket',
                        'cta_url' => '#katalog',
                        'sort_order' => 1,
                    ],
                ],
            ],
            'kilat-laundry' => [
                'site_title' => 'Kilat Laundry & Dry Clean',
                'tagline' => 'Cuci Bersih, Wangi Tahan Lama & Lacak Status Real-Time',
                'about_text' => 'Kilat Laundry melayani cucian kiloan, express 6 jam, dan bedcover dengan pelacakan posisi rak secara transparan.',
                'accent_color' => WebAccentColor::Blue,
                'whatsapp_number' => '6281200000003',
                'instagram_url' => 'https://instagram.com/kilatlaundry.id',
                'address_display' => 'Jl. Tebet Barat Dalam No. 18, Jakarta Selatan',
                'opening_hours' => 'Senin - Minggu, 07:00 - 21:00 WIB',
                'meta_description' => 'Pesan layanan laundry dan lacak progres cucian Anda di Kilat Laundry.',
                'banners' => [
                    [
                        'title' => 'Cuci Kilat Express 6 Jam',
                        'subtitle' => 'Pantau setiap tahapan pencucian hingga lokasi rak pengambilan.',
                        'cta_label' => 'Lacak Cucian',
                        'cta_url' => '#lacak-laundry',
                        'sort_order' => 1,
                    ],
                ],
            ],
            'kost-harmoni' => [
                'site_title' => 'Kost Harmoni Residence',
                'tagline' => 'Hunian Nyaman, Bersih & Strategis di Pusat Kota',
                'about_text' => 'Kost Harmoni menyediakan kamar AC dengan kamar mandi dalam, Wi-Fi berkecepatan tinggi, dan sistem tagihan transparan.',
                'accent_color' => WebAccentColor::Teal,
                'whatsapp_number' => '6281200000004',
                'instagram_url' => 'https://instagram.com/kostharmoni.id',
                'address_display' => 'Jl. Setiabudi Tengah No. 8, Jakarta Selatan',
                'opening_hours' => 'Kunjungan Survei: 09:00 - 18:00 WIB',
                'meta_description' => 'Informasi sewa kamar bulanan dan triwulan di Kost Harmoni.',
                'banners' => [
                    [
                        'title' => 'Kamar AC Siap Huni',
                        'subtitle' => 'Tersedia paket sewa bulanan dan triwulan dengan pembayaran praktis.',
                        'cta_label' => 'Lihat Kamar',
                        'cta_url' => '#katalog',
                        'sort_order' => 1,
                    ],
                ],
            ],
            'bimbel-cerdas' => [
                'site_title' => 'Bimbel Cerdas Academy',
                'tagline' => 'Bimbingan Belajar Intensif SMA, UTBK & Kelas Privat',
                'about_text' => 'Bimbel Cerdas mendampingi siswa mencapai target akademik dengan tutor berpengalaman dan evaluasi progres rutin.',
                'accent_color' => WebAccentColor::Indigo,
                'whatsapp_number' => '6281200000005',
                'instagram_url' => 'https://instagram.com/bimbelcerdas.id',
                'address_display' => 'Jl. Margonda Raya No. 88, Depok',
                'opening_hours' => 'Senin - Sabtu, 09:00 - 20:00 WIB',
                'meta_description' => 'Daftar program bimbingan belajar reguler dan privat di Bimbel Cerdas.',
                'banners' => [
                    [
                        'title' => 'Program Intensif Persiapan UTBK',
                        'subtitle' => 'Pilih kelas reguler 30 hari atau paket privat 12 sesi.',
                        'cta_label' => 'Daftar Sekarang',
                        'cta_url' => '#katalog',
                        'sort_order' => 1,
                    ],
                ],
            ],
            'prima-service' => [
                'site_title' => 'Prima Service & Engineering',
                'tagline' => 'Solusi Perbaikan, Instalasi & Maintenance Terpercaya',
                'about_text' => 'Prima Service menangani proyek instalasi gedung dan perawatan berkala dengan laporan tahapan pekerjaan yang terukur.',
                'accent_color' => WebAccentColor::Slate,
                'whatsapp_number' => '6281200000007',
                'instagram_url' => 'https://instagram.com/primaservice.id',
                'address_display' => 'Jl. Raya Kalimalang No. 42, Bekasi',
                'opening_hours' => 'Senin - Sabtu, 08:00 - 17:30 WIB',
                'meta_description' => 'Pesan layanan instalasi dan servis teknis profesional dari Prima Service.',
                'banners' => [
                    [
                        'title' => 'Paket Maintenance Gedung & Kantor',
                        'subtitle' => 'Dikerjakan teknisi tersertifikasi dengan garansi layanan.',
                        'cta_label' => 'Lihat Layanan',
                        'cta_url' => '#katalog',
                        'sort_order' => 1,
                    ],
                ],
            ],
            'kopi-nusantara' => [
                'site_title' => 'Kopi Nusantara Roastery & Cafe',
                'tagline' => 'Racikan Kopi Lokal Pilihan & Pemesanan QR Meja Cepat',
                'about_text' => 'Kopi Nusantara menyajikan minuman signature harian dan biji kopi single origin yang dapat dipesan online maupun lewat QR meja.',
                'accent_color' => WebAccentColor::Amber,
                'whatsapp_number' => '6281200000008',
                'instagram_url' => 'https://instagram.com/kopinusantara.id',
                'address_display' => 'Jl. Senopati No. 19, Jakarta Selatan',
                'opening_hours' => 'Senin - Minggu, 08:00 - 22:00 WIB',
                'meta_description' => 'Pesan kopi signature dan biji kopi Gayo di Kopi Nusantara.',
                'banners' => [
                    [
                        'title' => 'Promo Es Kopi Susu Gula Aren',
                        'subtitle' => 'Scan QR di meja Anda atau pesan langsung dari katalog online.',
                        'cta_label' => 'Pesan Menu',
                        'cta_url' => '#katalog',
                        'sort_order' => 1,
                    ],
                ],
            ],
            'gaya-studio' => [
                'site_title' => 'Gaya Studio Barbershop & Salon',
                'tagline' => 'Potongan Presisi, Perawatan Grooming & Paket Member',
                'about_text' => 'Gaya Studio memadukan kapster berpengalaman dengan sistem kuota member hemat untuk perawatan rutin Anda.',
                'accent_color' => WebAccentColor::Rose,
                'whatsapp_number' => '6281200000009',
                'instagram_url' => 'https://instagram.com/gayastudio.id',
                'address_display' => 'Jl. Cipete Raya No. 31, Jakarta Selatan',
                'opening_hours' => 'Selasa - Minggu, 10:00 - 21:00 WIB',
                'meta_description' => 'Booking layanan grooming dan paket member Gaya Studio.',
                'banners' => [
                    [
                        'title' => 'Paket Member Grooming 5x Kunjungan',
                        'subtitle' => 'Lebih hemat untuk perawatan haircut rutin bersama master stylist.',
                        'cta_label' => 'Lihat Paket',
                        'cta_url' => '#katalog',
                        'sort_order' => 1,
                    ],
                ],
            ],
            'nusantara-group' => [
                'site_title' => 'Nusantara Group Flagship Hub',
                'tagline' => 'Ekosistem Retail, Kafe, Laundry & Club Terintegrasi',
                'about_text' => 'Nusantara Group menggabungkan seluruh lini bisnis ritel, F&B, laundry express, dan keanggotaan club dalam satu platform.',
                'accent_color' => WebAccentColor::Slate,
                'whatsapp_number' => '6281200000010',
                'instagram_url' => 'https://instagram.com/nusantaragroup.id',
                'address_display' => 'Jl. Jend. Gatot Subroto Kav. 52, Jakarta Selatan',
                'opening_hours' => 'Senin - Minggu, 07:00 - 22:00 WIB',
                'meta_description' => 'Etalase resmi Nusantara Group untuk produk retail, kafe, laundry, dan club membership.',
                'banners' => [
                    [
                        'title' => 'Nusantara Flagship Omnichannel',
                        'subtitle' => 'Belanja merchandise, pesan menu kafe via QR, dan lacak laundry express.',
                        'cta_label' => 'Jelajahi Katalog',
                        'cta_url' => '#katalog',
                        'sort_order' => 1,
                    ],
                    [
                        'title' => 'Laundry Express & Club Membership',
                        'subtitle' => 'Pantau progres cucian dan nikmati akses Nusantara Club 30 hari.',
                        'cta_label' => 'Lihat Layanan',
                        'cta_url' => '#katalog',
                        'sort_order' => 2,
                    ],
                ],
            ],
        ];
    }
}
