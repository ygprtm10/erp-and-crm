<?php

declare(strict_types=1);

namespace Modules\Core\Database\Seeders;

use App\Models\Company;
use Illuminate\Database\Seeder;
use Modules\Core\Enums\CategoryType;
use Modules\Core\Enums\ContactType;
use Modules\Core\Enums\DiscountType;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Category;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\StockMovement;
use Modules\Core\Models\Tag;
use Modules\Core\Models\Voucher;
use Modules\Core\Services\StockMovementService;
use Modules\Platform\Models\CompanySetting;

/**
 * Seeds isolated branches, contacts, categories, products, opening stock, and vouchers for the 3 Kledo demo tenants.
 */
class CoreDemoSeeder extends Seeder
{
    /**
     * Run the database seeds strictly in local and testing environments.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $stockService = app(StockMovementService::class);

        foreach ($this->definitions() as $slug => $definition) {
            $company = Company::query()->where('slug', $slug)->first();

            if (! $company instanceof Company) {
                continue;
            }

            $this->seedCompanyCore($company, $definition, $stockService);
        }
    }

    /**
     * Seed branch, contacts, categories, products/variants, initial tracked stock, and vouchers for one company.
     *
     * @param  array<string, mixed>  $definition
     */
    private function seedCompanyCore(Company $company, array $definition, StockMovementService $stockService): void
    {
        $companyId = (int) $company->getKey();

        $mainBranch = Branch::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'code' => 'MAIN'],
                [
                    'name' => $definition['branch']['name'],
                    'address' => $definition['branch']['address'],
                    'phone' => $definition['branch']['phone'],
                    'is_main' => true,
                ],
            );

        foreach ($definition['contacts'] as $contactData) {
            $contactType = $contactData['type'] ?? match (true) {
                $contactData['is_customer'] && $contactData['is_vendor'] => ContactType::Both,
                $contactData['is_vendor'] && ! $contactData['is_customer'] => ContactType::Supplier,
                default => ContactType::Customer,
            };

            Contact::query()
                ->withoutGlobalScope('company')
                ->updateOrCreate(
                    ['company_id' => $companyId, 'code' => $contactData['code']],
                    [
                        'name' => $contactData['name'],
                        'email' => $contactData['email'],
                        'phone' => $contactData['phone'],
                        'address' => $contactData['address'] ?? null,
                        'type' => $contactType,
                        'is_customer' => $contactData['is_customer'],
                        'is_vendor' => $contactData['is_vendor'],
                        'is_member' => $contactData['is_member'],
                        'lead_stage' => $contactData['lead_stage'] ?? 'qualified',
                        'points_balance' => $contactData['points_balance'] ?? '0.00',
                    ],
                );
        }

        foreach ($definition['products'] as $productData) {
            $category = Category::query()
                ->withoutGlobalScope('company')
                ->firstOrCreate([
                    'company_id' => $companyId,
                    'name' => $productData['category_name'],
                    'type' => $productData['category_type'],
                ]);

            $product = Product::query()
                ->withoutGlobalScope('company')
                ->updateOrCreate(
                    ['company_id' => $companyId, 'slug' => $productData['slug']],
                    [
                        'category_id' => $category->getKey(),
                        'name' => $productData['name'],
                        'type' => $productData['product_type'],
                        'track_stock' => $productData['track_stock'],
                        'show_on_web' => false,
                    ],
                );

            $variant = ProductVariant::query()
                ->withoutGlobalScope('company')
                ->updateOrCreate(
                    ['company_id' => $companyId, 'sku' => $productData['sku']],
                    [
                        'product_id' => $product->getKey(),
                        'name' => $productData['variant_name'],
                        'barcode' => $productData['barcode'] ?? null,
                        'unit' => $productData['unit'],
                        'cost_price' => $productData['cost_price'],
                        'selling_price' => $productData['selling_price'],
                        'is_active' => true,
                    ],
                );

            if ($productData['track_stock'] && isset($productData['opening_stock'])) {
                /** Seed initial opening stock exactly once per variant to preserve seeder idempotency. */
                $alreadySeeded = StockMovement::query()
                    ->withoutGlobalScope('company')
                    ->where('company_id', $companyId)
                    ->where('branch_id', $mainBranch->getKey())
                    ->where('product_variant_id', $variant->getKey())
                    ->where('reference_type', 'seeder')
                    ->exists();

                if (! $alreadySeeded) {
                    $stockService->recordStockIn(
                        company: $company,
                        branch: $mainBranch,
                        variant: $variant,
                        quantity: $productData['opening_stock'],
                        unitCost: $productData['cost_price'],
                        referenceType: 'seeder',
                        referenceId: $variant->getKey(),
                        notes: "Initial opening stock for {$company->name}",
                    );
                }
            }
        }

        foreach ($definition['vouchers'] as $voucherData) {
            Voucher::query()
                ->withoutGlobalScope('company')
                ->updateOrCreate(
                    ['company_id' => $companyId, 'code' => $voucherData['code']],
                    [
                        'discount_type' => $voucherData['discount_type'],
                        'discount_value' => $voucherData['discount_value'],
                        'min_order_amount' => $voucherData['min_order_amount'],
                        'quota' => $voucherData['quota'],
                        'used_count' => 0,
                        'starts_at' => now()->subDay(),
                        'ends_at' => now()->addMonth(),
                    ],
                );
        }

        $seededTagsBySlug = [];
        foreach ($definition['tags'] ?? [] as $tagData) {
            $tag = Tag::query()
                ->withoutGlobalScope('company')
                ->updateOrCreate(
                    ['company_id' => $companyId, 'slug' => $tagData['slug']],
                    [
                        'name' => $tagData['name'],
                        'color' => $tagData['color'],
                        'is_active' => true,
                    ],
                );

            $seededTagsBySlug[$tag->slug] = $tag;
        }

        $defaultPosTagSlug = $definition['default_pos_tag_slug'] ?? null;
        if (is_string($defaultPosTagSlug) && isset($seededTagsBySlug[$defaultPosTagSlug])) {
            CompanySetting::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->update([
                    'default_pos_tag_id' => $seededTagsBySlug[$defaultPosTagSlug]->getKey(),
                ]);
        }
    }

    /**
     * Return Kledo-aligned Core master data definitions keyed by company slug.
     *
     * @return array<string, array<string, mixed>>
     */
    private function definitions(): array
    {
        return [
            'rusunawa-sejahtera' => [
                'branch' => [
                    'name' => 'Rusunawa Sejahtera - Tower A & Warung',
                    'address' => 'Jl. Raya Sejahtera No. 88, Bekasi',
                    'phone' => '0218890100',
                ],
                'contacts' => [
                    [
                        'code' => 'PENGHUNI-101',
                        'name' => 'Ahmad Fauzi (Kamar 101)',
                        'email' => 'ahmad.101@example.com',
                        'phone' => '081310000101',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => false,
                    ],
                    [
                        'code' => 'PENGHUNI-102',
                        'name' => 'Siti Rahmawati (Kamar 102)',
                        'email' => 'siti.102@example.com',
                        'phone' => '081310000102',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => false,
                    ],
                    [
                        'code' => 'PENGHUNI-205',
                        'name' => 'Dedi Kurniawan (Kamar 205)',
                        'email' => 'dedi.205@example.com',
                        'phone' => '081310000205',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => false,
                    ],
                    [
                        'code' => 'VEND-001',
                        'name' => 'PT Sumber Grosir & Deterjen',
                        'email' => 'supply@sumbergrosir.test',
                        'phone' => '0218890909',
                        'type' => ContactType::Supplier,
                        'is_customer' => false,
                        'is_vendor' => true,
                        'is_member' => false,
                    ],
                    [
                        'code' => 'SUPP-002',
                        'name' => 'Agen Grosir Sembako Makmur',
                        'email' => 'order@sembakomakmur.test',
                        'phone' => '0218890910',
                        'type' => ContactType::Supplier,
                        'is_customer' => false,
                        'is_vendor' => true,
                        'is_member' => false,
                    ],
                ],
                'products' => [
                    /** Lini 1: Warung — produk barang berstok dijual via Kasir POS. */
                    [
                        'category_name' => 'Warung & Kebutuhan Harian',
                        'category_type' => CategoryType::Product,
                        'slug' => 'air-galon',
                        'name' => 'Air Galon',
                        'product_type' => ProductType::Goods,
                        'track_stock' => true,
                        'sku' => 'WRG-GALON-19L',
                        'variant_name' => 'Galon 19 Liter',
                        'barcode' => '8992001001001',
                        'unit' => ProductUnit::Pcs,
                        'cost_price' => '16000.0000',
                        'selling_price' => '22000.0000',
                        'opening_stock' => '40.00',
                    ],
                    [
                        'category_name' => 'Warung & Kebutuhan Harian',
                        'category_type' => CategoryType::Product,
                        'slug' => 'mi-instan',
                        'name' => 'Mi Instan',
                        'product_type' => ProductType::Goods,
                        'track_stock' => true,
                        'sku' => 'WRG-MIE-GRG',
                        'variant_name' => 'Goreng Original',
                        'barcode' => '8992001001002',
                        'unit' => ProductUnit::Pcs,
                        'cost_price' => '2800.0000',
                        'selling_price' => '4000.0000',
                        'opening_stock' => '120.00',
                    ],
                    [
                        'category_name' => 'Warung & Kebutuhan Harian',
                        'category_type' => CategoryType::Product,
                        'slug' => 'sabun-mandi',
                        'name' => 'Sabun Mandi',
                        'product_type' => ProductType::Goods,
                        'track_stock' => true,
                        'sku' => 'WRG-SABUN-80G',
                        'variant_name' => 'Batang 80g',
                        'barcode' => '8992001001003',
                        'unit' => ProductUnit::Pcs,
                        'cost_price' => '3500.0000',
                        'selling_price' => '5500.0000',
                        'opening_stock' => '60.00',
                    ],
                    /** Lini 2: Sewa Kamar — produk jasa non-stok ditagihkan via Tagihan Penjualan & /pay. */
                    [
                        'category_name' => 'Sewa Kamar & Iuran Rusun',
                        'category_type' => CategoryType::Service,
                        'slug' => 'sewa-kamar-tipe-a-bulanan',
                        'name' => 'Sewa Kamar Tipe A Bulanan',
                        'product_type' => ProductType::Service,
                        'track_stock' => false,
                        'sku' => 'KMR-TIPE-A',
                        'variant_name' => 'Bulanan Standard',
                        'unit' => ProductUnit::Paket,
                        'cost_price' => '0.0000',
                        'selling_price' => '750000.0000',
                    ],
                    [
                        'category_name' => 'Sewa Kamar & Iuran Rusun',
                        'category_type' => CategoryType::Service,
                        'slug' => 'sewa-kamar-tipe-b-bulanan',
                        'name' => 'Sewa Kamar Tipe B Bulanan',
                        'product_type' => ProductType::Service,
                        'track_stock' => false,
                        'sku' => 'KMR-TIPE-B',
                        'variant_name' => 'Bulanan AC',
                        'unit' => ProductUnit::Paket,
                        'cost_price' => '0.0000',
                        'selling_price' => '950000.0000',
                    ],
                    [
                        'category_name' => 'Sewa Kamar & Iuran Rusun',
                        'category_type' => CategoryType::Service,
                        'slug' => 'iuran-kebersihan-dan-air',
                        'name' => 'Iuran Kebersihan & Air',
                        'product_type' => ProductType::Service,
                        'track_stock' => false,
                        'sku' => 'IURAN-AIR-BLN',
                        'variant_name' => 'Per Bulan',
                        'unit' => ProductUnit::Paket,
                        'cost_price' => '0.0000',
                        'selling_price' => '75000.0000',
                    ],
                    /** Lini 3: Laundry — produk jasa non-stok mendukung kuantitas desimal kg. */
                    [
                        'category_name' => 'Jasa Laundry Rusun',
                        'category_type' => CategoryType::Service,
                        'slug' => 'cuci-setrika-kiloan',
                        'name' => 'Cuci Setrika Kiloan',
                        'product_type' => ProductType::Service,
                        'track_stock' => false,
                        'sku' => 'LND-KILOAN',
                        'variant_name' => 'Reguler per Kg',
                        'unit' => ProductUnit::Kg,
                        'cost_price' => '2000.0000',
                        'selling_price' => '8000.0000',
                    ],
                    [
                        'category_name' => 'Jasa Laundry Rusun',
                        'category_type' => CategoryType::Service,
                        'slug' => 'cuci-bedcover',
                        'name' => 'Cuci Bedcover',
                        'product_type' => ProductType::Service,
                        'track_stock' => false,
                        'sku' => 'LND-BEDCOVER',
                        'variant_name' => 'Ukuran Besar',
                        'unit' => ProductUnit::Pcs,
                        'cost_price' => '8000.0000',
                        'selling_price' => '25000.0000',
                    ],
                ],
                'vouchers' => [
                    [
                        'code' => 'WARGA10',
                        'discount_type' => DiscountType::Percent,
                        'discount_value' => '10.0000',
                        'min_order_amount' => '50000.0000',
                        'quota' => 100,
                    ],
                ],
                'tags' => [
                    ['name' => 'Warung', 'slug' => 'warung', 'color' => 'success'],
                    ['name' => 'Sewa Kamar', 'slug' => 'sewa-kamar', 'color' => 'primary'],
                    ['name' => 'Laundry', 'slug' => 'laundry', 'color' => 'info'],
                ],
                'default_pos_tag_slug' => 'warung',
            ],
            'toko-maju' => [
                'branch' => [
                    'name' => 'Toko Maju - Pusat',
                    'address' => 'Jl. Sudirman No. 10, Jakarta Pusat',
                    'phone' => '0215550101',
                ],
                'contacts' => [
                    [
                        'code' => 'CUST-001',
                        'name' => 'Budi Santoso',
                        'email' => 'budi@example.com',
                        'phone' => '081311112222',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => false,
                    ],
                    [
                        'code' => 'VEND-001',
                        'name' => 'PT Distribusi Sembako Jaya',
                        'email' => 'supply@sembakojaya.test',
                        'phone' => '0215550909',
                        'is_customer' => false,
                        'is_vendor' => true,
                        'is_member' => false,
                    ],
                ],
                'products' => [
                    [
                        'category_name' => 'Produk Retail & Sembako',
                        'category_type' => CategoryType::Product,
                        'slug' => 'kopi-arabika-250g',
                        'name' => 'Kopi Arabika 250g',
                        'product_type' => ProductType::Goods,
                        'track_stock' => true,
                        'sku' => 'KOPI-ARB-250',
                        'variant_name' => 'Kemasan 250g',
                        'barcode' => '8991002003001',
                        'unit' => ProductUnit::Pcs,
                        'cost_price' => '45000.0000',
                        'selling_price' => '75000.0000',
                        'opening_stock' => '50.00',
                    ],
                    [
                        'category_name' => 'Produk Retail & Sembako',
                        'category_type' => CategoryType::Product,
                        'slug' => 'beras-pandan-wangi-5kg',
                        'name' => 'Beras Pandan Wangi 5kg',
                        'product_type' => ProductType::Goods,
                        'track_stock' => true,
                        'sku' => 'BERAS-PW-5KG',
                        'variant_name' => 'Karung 5kg',
                        'barcode' => '8991002003002',
                        'unit' => ProductUnit::Pcs,
                        'cost_price' => '60000.0000',
                        'selling_price' => '75000.0000',
                        'opening_stock' => '40.00',
                    ],
                    [
                        'category_name' => 'Produk Retail & Sembako',
                        'category_type' => CategoryType::Product,
                        'slug' => 'minyak-goreng-2l',
                        'name' => 'Minyak Goreng 2L',
                        'product_type' => ProductType::Goods,
                        'track_stock' => true,
                        'sku' => 'MINYAK-GRG-2L',
                        'variant_name' => 'Pouch 2 Liter',
                        'barcode' => '8991002003003',
                        'unit' => ProductUnit::Pcs,
                        'cost_price' => '28000.0000',
                        'selling_price' => '36000.0000',
                        'opening_stock' => '60.00',
                    ],
                ],
                'vouchers' => [
                    [
                        'code' => 'HEMAT10',
                        'discount_type' => DiscountType::Percent,
                        'discount_value' => '10.0000',
                        'min_order_amount' => '50000.0000',
                        'quota' => 100,
                    ],
                ],
                'tags' => [
                    ['name' => 'Retail', 'slug' => 'retail', 'color' => 'primary'],
                ],
                'default_pos_tag_slug' => 'retail',
            ],
            'cv-mandiri-jasa' => [
                'branch' => [
                    'name' => 'CV Mandiri Jasa - Kantor Pusat',
                    'address' => 'Jl. Gatot Subroto Kav. 24, Bandung',
                    'phone' => '0224201900',
                ],
                'contacts' => [
                    [
                        'code' => 'CUST-001',
                        'name' => 'PT Mitra Solusi Nusantara',
                        'email' => 'finance@mitrasolusi.test',
                        'phone' => '081322223333',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => false,
                    ],
                    [
                        'code' => 'CUST-002',
                        'name' => 'Klinik Sehat Sentosa',
                        'email' => 'admin@kliniksentosa.test',
                        'phone' => '081322224444',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => false,
                    ],
                    [
                        'code' => 'VEND-001',
                        'name' => 'PT Distributor Perangkat Kantor',
                        'email' => 'sales@perangkatkantor.test',
                        'phone' => '0224201999',
                        'is_customer' => false,
                        'is_vendor' => true,
                        'is_member' => false,
                    ],
                ],
                'products' => [
                    [
                        'category_name' => 'Layanan Jasa & Pemeliharaan',
                        'category_type' => CategoryType::Service,
                        'slug' => 'jasa-konsultasi-pemeliharaan-it',
                        'name' => 'Jasa Konsultasi & Pemeliharaan IT',
                        'product_type' => ProductType::Service,
                        'track_stock' => false,
                        'sku' => 'JASA-IT-MTN',
                        'variant_name' => 'Paket Bulanan',
                        'unit' => ProductUnit::Paket,
                        'cost_price' => '250000.0000',
                        'selling_price' => '1250000.0000',
                    ],
                    [
                        'category_name' => 'Layanan Jasa & Pemeliharaan',
                        'category_type' => CategoryType::Service,
                        'slug' => 'jasa-instalasi-jaringan',
                        'name' => 'Jasa Instalasi Jaringan',
                        'product_type' => ProductType::Service,
                        'track_stock' => false,
                        'sku' => 'JASA-NET-INS',
                        'variant_name' => 'Per Proyek',
                        'unit' => ProductUnit::Paket,
                        'cost_price' => '300000.0000',
                        'selling_price' => '1500000.0000',
                    ],
                    [
                        'category_name' => 'Pengadaan Perangkat',
                        'category_type' => CategoryType::Product,
                        'slug' => 'router-bisnis-dual-band',
                        'name' => 'Router Bisnis Dual-Band',
                        'product_type' => ProductType::Goods,
                        'track_stock' => true,
                        'sku' => 'BRG-RTR-PRO',
                        'variant_name' => 'Unit Standar',
                        'barcode' => '8993001001001',
                        'unit' => ProductUnit::Pcs,
                        'cost_price' => '550000.0000',
                        'selling_price' => '850000.0000',
                        'opening_stock' => '15.00',
                    ],
                ],
                'vouchers' => [
                    [
                        'code' => 'JASA50K',
                        'discount_type' => DiscountType::Fixed,
                        'discount_value' => '50000.0000',
                        'min_order_amount' => '500000.0000',
                        'quota' => 50,
                    ],
                ],
                'tags' => [
                    ['name' => 'Jasa', 'slug' => 'jasa', 'color' => 'primary'],
                    ['name' => 'Pengadaan', 'slug' => 'pengadaan', 'color' => 'info'],
                ],
            ],
        ];
    }
}
