<?php

declare(strict_types=1);

namespace Modules\Core\Database\Seeders;

use App\Models\Company;
use Illuminate\Database\Seeder;
use Modules\Core\Enums\CategoryType;
use Modules\Core\Enums\DiscountType;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Category;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\StockMovement;
use Modules\Core\Models\Voucher;
use Modules\Core\Services\StockMovementService;

/**
 * Seeds isolated industry-specific branches, CRM contacts, categories, products, opening stock, and vouchers for all 10 demo tenants.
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
     * Seed branch, CRM contacts, categories, products/variants, initial tracked stock, and vouchers for one company.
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
            Contact::query()
                ->withoutGlobalScope('company')
                ->updateOrCreate(
                    ['company_id' => $companyId, 'code' => $contactData['code']],
                    [
                        'name' => $contactData['name'],
                        'email' => $contactData['email'],
                        'phone' => $contactData['phone'],
                        'address' => $contactData['address'] ?? null,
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
                        'show_on_web' => $productData['show_on_web'],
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
    }

    /**
     * Return industry-aligned Core master data definitions keyed by company slug.
     *
     * @return array<string, array<string, mixed>>
     */
    private function definitions(): array
    {
        return [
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
                        'show_on_web' => false,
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
                        'show_on_web' => false,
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
                        'show_on_web' => false,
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
            ],
            'gym-sehat' => [
                'branch' => [
                    'name' => 'Gym Sehat - Utama',
                    'address' => 'Jl. Kemang Raya No. 25, Jakarta Selatan',
                    'phone' => '0215550202',
                ],
                'contacts' => [
                    [
                        'code' => 'MEM-001',
                        'name' => 'Andi Pratama',
                        'email' => 'andi@example.com',
                        'phone' => '081399998888',
                        'address' => 'Jl. Kemang Timur No. 14, Jakarta Selatan',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                        'lead_stage' => 'won',
                        'points_balance' => '250.00',
                    ],
                    [
                        'code' => 'MEM-002',
                        'name' => 'Siti Rahma',
                        'email' => 'siti.member@example.com',
                        'phone' => '081377776666',
                        'address' => 'Jl. Bangka Raya No. 22, Jakarta Selatan',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                        'lead_stage' => 'won',
                        'points_balance' => '180.00',
                    ],
                    [
                        'code' => 'MEM-003',
                        'name' => 'Doni Kusuma',
                        'email' => 'doni.member@example.com',
                        'phone' => '081355554444',
                        'address' => 'Jl. Ampera Raya No. 8, Jakarta Selatan',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                        'lead_stage' => 'won',
                        'points_balance' => '420.00',
                    ],
                    [
                        'code' => 'MEM-004',
                        'name' => 'Rina Wijaya',
                        'email' => 'rina.wijaya@example.com',
                        'phone' => '081311223304',
                        'address' => 'Jl. Cipete Selatan No. 19, Jakarta Selatan',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                        'lead_stage' => 'won',
                        'points_balance' => '310.00',
                    ],
                    [
                        'code' => 'MEM-005',
                        'name' => 'Bagus Setiawan',
                        'email' => 'bagus.setiawan@example.com',
                        'phone' => '081311223305',
                        'address' => 'Jl. Dharmawangsa VI No. 5, Jakarta Selatan',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                        'lead_stage' => 'won',
                        'points_balance' => '150.00',
                    ],
                    [
                        'code' => 'MEM-006',
                        'name' => 'Nadia Larasati',
                        'email' => 'nadia.larasati@example.com',
                        'phone' => '081311223306',
                        'address' => 'Jl. Senopati Dalam No. 11, Jakarta Selatan',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                        'lead_stage' => 'won',
                        'points_balance' => '540.00',
                    ],
                    [
                        'code' => 'MEM-007',
                        'name' => 'Fajar Nugroho',
                        'email' => 'fajar.nugroho@example.com',
                        'phone' => '081311223307',
                        'address' => 'Jl. Benda Raya No. 33, Kemang, Jakarta Selatan',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                        'lead_stage' => 'won',
                        'points_balance' => '90.00',
                    ],
                    [
                        'code' => 'MEM-008',
                        'name' => 'Clarissa Tan',
                        'email' => 'clarissa.tan@example.com',
                        'phone' => '081311223308',
                        'address' => 'Jl. Pondok Indah Blok PB-7, Jakarta Selatan',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                        'lead_stage' => 'won',
                        'points_balance' => '620.00',
                    ],
                    [
                        'code' => 'MEM-009',
                        'name' => 'Dimas Saputra',
                        'email' => 'dimas.saputra@example.com',
                        'phone' => '081311223309',
                        'address' => 'Jl. Antasari No. 41, Cilandak, Jakarta Selatan',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                        'lead_stage' => 'won',
                        'points_balance' => '75.00',
                    ],
                    [
                        'code' => 'MEM-010',
                        'name' => 'Maya Puspita',
                        'email' => 'maya.puspita@example.com',
                        'phone' => '081311223310',
                        'address' => 'Jl. Pejaten Barat No. 27, Jakarta Selatan',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                        'lead_stage' => 'won',
                        'points_balance' => '200.00',
                    ],
                    [
                        'code' => 'MEM-011',
                        'name' => 'Rendra Maulana',
                        'email' => 'rendra.maulana@example.com',
                        'phone' => '081311223311',
                        'address' => 'Jl. Mampang Prapatan XIV No. 9, Jakarta Selatan',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                        'lead_stage' => 'won',
                        'points_balance' => '130.00',
                    ],
                    [
                        'code' => 'MEM-012',
                        'name' => 'Putri Anggraini',
                        'email' => 'putri.anggraini@example.com',
                        'phone' => '081311223312',
                        'address' => 'Jl. Tebet Timur Dalam II No. 16, Jakarta Selatan',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                        'lead_stage' => 'won',
                        'points_balance' => '295.00',
                    ],
                    [
                        'code' => 'MEM-013',
                        'name' => 'Hendra Gunawan',
                        'email' => 'hendra.gunawan@example.com',
                        'phone' => '081311223313',
                        'address' => 'Jl. Radio Dalam No. 50, Kebayoran Baru',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                        'lead_stage' => 'won',
                        'points_balance' => '40.00',
                    ],
                    [
                        'code' => 'MEM-014',
                        'name' => 'Laras Wulandari',
                        'email' => 'laras.wulandari@example.com',
                        'phone' => '081311223314',
                        'address' => 'Jl. Wijaya IX No. 12, Kebayoran Baru',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                        'lead_stage' => 'won',
                        'points_balance' => '360.00',
                    ],
                    [
                        'code' => 'CUST-GYM-01',
                        'name' => 'Kevin Hartono',
                        'email' => 'kevin.hartono@example.com',
                        'phone' => '081322334401',
                        'address' => 'Jl. Panglima Polim V No. 7, Jakarta Selatan',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => false,
                        'lead_stage' => 'qualified',
                        'points_balance' => '0.00',
                    ],
                    [
                        'code' => 'CUST-GYM-02',
                        'name' => 'Salsa Permata',
                        'email' => 'salsa.permata@example.com',
                        'phone' => '081322334402',
                        'address' => 'Jl. Gandaria Tengah III No. 15, Jakarta Selatan',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => false,
                        'lead_stage' => 'contacted',
                        'points_balance' => '0.00',
                    ],
                    [
                        'code' => 'CUST-GYM-03',
                        'name' => 'Yoga Pradipta',
                        'email' => 'yoga.pradipta@example.com',
                        'phone' => '081322334403',
                        'address' => 'Jl. Fatmawati Raya No. 64, Jakarta Selatan',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => false,
                        'lead_stage' => 'new',
                        'points_balance' => '0.00',
                    ],
                    [
                        'code' => 'VEND-GYM-01',
                        'name' => 'PT Nutrisi Atlet Prima',
                        'email' => 'sales@nutrisiatlet.test',
                        'phone' => '0215550211',
                        'address' => 'Kawasan Industri Pulogadung Kav. 12, Jakarta Timur',
                        'is_customer' => false,
                        'is_vendor' => true,
                        'is_member' => false,
                        'lead_stage' => 'won',
                        'points_balance' => '0.00',
                    ],
                    [
                        'code' => 'VEND-GYM-02',
                        'name' => 'CV Baja Bugar Equipment',
                        'email' => 'support@bajabugar.test',
                        'phone' => '0215550222',
                        'address' => 'Jl. Daan Mogot Km. 11 No. 88, Jakarta Barat',
                        'is_customer' => false,
                        'is_vendor' => true,
                        'is_member' => false,
                        'lead_stage' => 'won',
                        'points_balance' => '0.00',
                    ],
                    [
                        'code' => 'VEND-GYM-03',
                        'name' => 'UD Segar Mineral & Handuk',
                        'email' => 'order@segarmineral.test',
                        'phone' => '0215550233',
                        'address' => 'Jl. Pasar Minggu Raya No. 39, Jakarta Selatan',
                        'is_customer' => false,
                        'is_vendor' => true,
                        'is_member' => false,
                        'lead_stage' => 'qualified',
                        'points_balance' => '0.00',
                    ],
                ],
                'products' => [
                    [
                        'category_name' => 'Paket Membership',
                        'category_type' => CategoryType::Membership,
                        'slug' => 'paket-bulanan-all-access',
                        'name' => 'Paket Bulanan All-Access',
                        'product_type' => ProductType::Membership,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'GYM-MONTHLY-01',
                        'variant_name' => '1 Bulan Unlimited',
                        'unit' => ProductUnit::Paket,
                        'cost_price' => '0.0000',
                        'selling_price' => '350000.0000',
                    ],
                    [
                        'category_name' => 'Paket Membership',
                        'category_type' => CategoryType::Membership,
                        'slug' => 'paket-kuota-10-kunjungan',
                        'name' => 'Paket Kuota 10 Kunjungan',
                        'product_type' => ProductType::Membership,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'GYM-VISIT-10',
                        'variant_name' => '10x Visit Pass',
                        'unit' => ProductUnit::Visit,
                        'cost_price' => '0.0000',
                        'selling_price' => '450000.0000',
                    ],
                ],
                'vouchers' => [],
            ],
            'kilat-laundry' => [
                'branch' => [
                    'name' => 'Kilat Laundry - Pusat',
                    'address' => 'Jl. Tebet Barat Dalam No. 18, Jakarta Selatan',
                    'phone' => '0215550303',
                ],
                'contacts' => [
                    [
                        'code' => 'CUST-LND-01',
                        'name' => 'Dewi Kartika',
                        'email' => 'dewi.laundry@example.com',
                        'phone' => '081244445555',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => false,
                    ],
                    [
                        'code' => 'CUST-LND-02',
                        'name' => 'Hendra Wijaya',
                        'email' => 'hendra.laundry@example.com',
                        'phone' => '081244446666',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => false,
                    ],
                    [
                        'code' => 'VEND-LND-01',
                        'name' => 'CV Deterjen Wangi Bersih',
                        'email' => 'order@deterjenwangi.test',
                        'phone' => '0215550399',
                        'is_customer' => false,
                        'is_vendor' => true,
                        'is_member' => false,
                    ],
                ],
                'products' => [
                    [
                        'category_name' => 'Layanan Laundry',
                        'category_type' => CategoryType::Service,
                        'slug' => 'cuci-komplit-kiloan',
                        'name' => 'Cuci Komplit Kiloan',
                        'product_type' => ProductType::Service,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'LND-CUCI-KOMPLIT',
                        'variant_name' => 'Reguler 2 Hari',
                        'unit' => ProductUnit::Kg,
                        'cost_price' => '2500.0000',
                        'selling_price' => '8000.0000',
                    ],
                    [
                        'category_name' => 'Layanan Laundry',
                        'category_type' => CategoryType::Service,
                        'slug' => 'cuci-kilat-express-6-jam',
                        'name' => 'Cuci Kilat Express 6 Jam',
                        'product_type' => ProductType::Service,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'LND-CUCI-EXPRESS',
                        'variant_name' => 'Selesai Hari Sama',
                        'unit' => ProductUnit::Kg,
                        'cost_price' => '4000.0000',
                        'selling_price' => '14000.0000',
                    ],
                    [
                        'category_name' => 'Layanan Laundry',
                        'category_type' => CategoryType::Service,
                        'slug' => 'laundry-bedcover-besar',
                        'name' => 'Laundry Bedcover Besar',
                        'product_type' => ProductType::Service,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'LND-BEDCOVER-LG',
                        'variant_name' => 'Ukuran King / Queen',
                        'unit' => ProductUnit::Pcs,
                        'cost_price' => '10000.0000',
                        'selling_price' => '35000.0000',
                    ],
                ],
                'vouchers' => [
                    [
                        'code' => 'CUCIHEMAT15',
                        'discount_type' => DiscountType::Percent,
                        'discount_value' => '15.0000',
                        'min_order_amount' => '30000.0000',
                        'quota' => 50,
                    ],
                ],
            ],
            'kost-harmoni' => [
                'branch' => [
                    'name' => 'Kost Harmoni - Blok A',
                    'address' => 'Jl. Setiabudi Tengah No. 8, Jakarta Selatan',
                    'phone' => '0215550404',
                ],
                'contacts' => [
                    [
                        'code' => 'KST-001',
                        'name' => 'Raka Pratama',
                        'email' => 'raka.kost@example.com',
                        'phone' => '081366661111',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                    ],
                    [
                        'code' => 'KST-002',
                        'name' => 'Nadia Putri',
                        'email' => 'nadia.kost@example.com',
                        'phone' => '081366662222',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                    ],
                    [
                        'code' => 'VEND-KST-01',
                        'name' => 'CV Perawatan Gedung Harmoni',
                        'email' => 'billing@perawatangedung.test',
                        'phone' => '0215550499',
                        'is_customer' => false,
                        'is_vendor' => true,
                        'is_member' => false,
                    ],
                ],
                'products' => [
                    [
                        'category_name' => 'Sewa Kamar Kost',
                        'category_type' => CategoryType::Membership,
                        'slug' => 'sewa-kamar-ac-bulanan',
                        'name' => 'Sewa Kamar AC + Kamar Mandi Dalam',
                        'product_type' => ProductType::Membership,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'KST-KAMAR-AC',
                        'variant_name' => 'Sewa 30 Hari',
                        'unit' => ProductUnit::Paket,
                        'cost_price' => '0.0000',
                        'selling_price' => '1500000.0000',
                    ],
                    [
                        'category_name' => 'Sewa Kamar Kost',
                        'category_type' => CategoryType::Membership,
                        'slug' => 'sewa-kamar-ac-triwulan',
                        'name' => 'Sewa Kamar AC Paket Triwulan',
                        'product_type' => ProductType::Membership,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'KST-KAMAR-3BLN',
                        'variant_name' => 'Sewa 90 Hari',
                        'unit' => ProductUnit::Paket,
                        'cost_price' => '0.0000',
                        'selling_price' => '4200000.0000',
                    ],
                ],
                'vouchers' => [],
            ],
            'bimbel-cerdas' => [
                'branch' => [
                    'name' => 'Bimbel Cerdas - Kampus Utama',
                    'address' => 'Jl. Margonda Raya No. 88, Depok',
                    'phone' => '0215550505',
                ],
                'contacts' => [
                    [
                        'code' => 'SIS-001',
                        'name' => 'Farhan Hakim',
                        'email' => 'farhan.siswa@example.com',
                        'phone' => '081377771111',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                    ],
                    [
                        'code' => 'SIS-002',
                        'name' => 'Alya Ramadhani',
                        'email' => 'alya.siswa@example.com',
                        'phone' => '081377772222',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                    ],
                ],
                'products' => [
                    [
                        'category_name' => 'Program Belajar',
                        'category_type' => CategoryType::Membership,
                        'slug' => 'bimbel-reguler-30-hari',
                        'name' => 'Bimbel Reguler SMA/UTBK',
                        'product_type' => ProductType::Membership,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'BMB-REG-30',
                        'variant_name' => 'Kelas Reguler 30 Hari',
                        'unit' => ProductUnit::Paket,
                        'cost_price' => '0.0000',
                        'selling_price' => '450000.0000',
                    ],
                    [
                        'category_name' => 'Program Belajar',
                        'category_type' => CategoryType::Membership,
                        'slug' => 'bimbel-privat-12-sesi',
                        'name' => 'Paket Privat Intensif 12 Sesi',
                        'product_type' => ProductType::Membership,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'BMB-PRIVAT-12',
                        'variant_name' => '12 Sesi Tatap Muka',
                        'unit' => ProductUnit::Visit,
                        'cost_price' => '0.0000',
                        'selling_price' => '1200000.0000',
                    ],
                ],
                'vouchers' => [],
            ],
            'sinergi-karya' => [
                'branch' => [
                    'name' => 'PT Sinergi Karya - Head Office',
                    'address' => 'Menara Kuningan Lt. 12, Jakarta Selatan',
                    'phone' => '0215550606',
                ],
                'contacts' => [
                    [
                        'code' => 'KLIEN-001',
                        'name' => 'PT Maju Bersama Abadi',
                        'email' => 'procurement@majubersama.test',
                        'phone' => '0215550611',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => false,
                    ],
                    [
                        'code' => 'VEND-CORP-01',
                        'name' => 'PT Solusi Infrastruktur Awan',
                        'email' => 'ar@solusiawan.test',
                        'phone' => '0215550699',
                        'is_customer' => false,
                        'is_vendor' => true,
                        'is_member' => false,
                    ],
                ],
                'products' => [
                    [
                        'category_name' => 'Layanan Korporat',
                        'category_type' => CategoryType::Service,
                        'slug' => 'jasa-konsultasi-manajemen',
                        'name' => 'Jasa Konsultasi Manajemen & Sistem',
                        'product_type' => ProductType::Service,
                        'track_stock' => false,
                        'show_on_web' => false,
                        'sku' => 'CORP-KONSULTASI-01',
                        'variant_name' => 'Paket Bulanan Retainer',
                        'unit' => ProductUnit::Paket,
                        'cost_price' => '2500000.0000',
                        'selling_price' => '15000000.0000',
                    ],
                    [
                        'category_name' => 'Layanan Korporat',
                        'category_type' => CategoryType::Service,
                        'slug' => 'audit-operasional-cabang',
                        'name' => 'Audit Operasional & SOP',
                        'product_type' => ProductType::Service,
                        'track_stock' => false,
                        'show_on_web' => false,
                        'sku' => 'CORP-AUDIT-01',
                        'variant_name' => 'Per Proyek Evaluasi',
                        'unit' => ProductUnit::Paket,
                        'cost_price' => '1500000.0000',
                        'selling_price' => '8500000.0000',
                    ],
                ],
                'vouchers' => [],
            ],
            'prima-service' => [
                'branch' => [
                    'name' => 'Prima Service - Workshop Utama',
                    'address' => 'Jl. Raya Kalimalang No. 42, Bekasi',
                    'phone' => '0215550707',
                ],
                'contacts' => [
                    [
                        'code' => 'KLIEN-SVC-01',
                        'name' => 'CV Karya Mandiri',
                        'email' => 'finance@karyamandiri.test',
                        'phone' => '081388881111',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => false,
                    ],
                    [
                        'code' => 'VEND-SVC-01',
                        'name' => 'Toko Sparepart Jaya',
                        'email' => 'sales@sparepartjaya.test',
                        'phone' => '0215550799',
                        'is_customer' => false,
                        'is_vendor' => true,
                        'is_member' => false,
                    ],
                ],
                'products' => [
                    [
                        'category_name' => 'Jasa Proyek & Servis',
                        'category_type' => CategoryType::Service,
                        'slug' => 'paket-servis-instalasi-proyek',
                        'name' => 'Paket Instalasi & Perawatan AC Gedung',
                        'product_type' => ProductType::Service,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'SVC-PROYEK-AC',
                        'variant_name' => 'Paket 5 Unit + Material',
                        'unit' => ProductUnit::Paket,
                        'cost_price' => '600000.0000',
                        'selling_price' => '1500000.0000',
                    ],
                    [
                        'category_name' => 'Jasa Proyek & Servis',
                        'category_type' => CategoryType::Service,
                        'slug' => 'servis-berkala-unit',
                        'name' => 'Servis & Pembersihan Berkala',
                        'product_type' => ProductType::Service,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'SVC-BERKALA-01',
                        'variant_name' => 'Per Kunjungan Teknis',
                        'unit' => ProductUnit::Pcs,
                        'cost_price' => '80000.0000',
                        'selling_price' => '250000.0000',
                    ],
                ],
                'vouchers' => [],
            ],
            'kopi-nusantara' => [
                'branch' => [
                    'name' => 'Kopi Nusantara - Flagship Cafe',
                    'address' => 'Jl. Senopati No. 19, Jakarta Selatan',
                    'phone' => '0215550808',
                ],
                'contacts' => [
                    [
                        'code' => 'CUST-KFE-01',
                        'name' => 'Tari Melati',
                        'email' => 'tari.cafe@example.com',
                        'phone' => '081355551111',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => false,
                    ],
                    [
                        'code' => 'VEND-KFE-01',
                        'name' => 'Roastery Gayo Mandiri',
                        'email' => 'roastery@gayomandiri.test',
                        'phone' => '0215550899',
                        'is_customer' => false,
                        'is_vendor' => true,
                        'is_member' => false,
                    ],
                ],
                'products' => [
                    [
                        'category_name' => 'Minuman & Kafe',
                        'category_type' => CategoryType::Menu,
                        'slug' => 'es-kopi-susu-gula-aren',
                        'name' => 'Es Kopi Susu Gula Aren',
                        'product_type' => ProductType::Menu,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'MENU-KOPI-SUSU',
                        'variant_name' => 'Regular Ice',
                        'unit' => ProductUnit::Pcs,
                        'cost_price' => '8000.0000',
                        'selling_price' => '22000.0000',
                    ],
                    [
                        'category_name' => 'Minuman & Kafe',
                        'category_type' => CategoryType::Menu,
                        'slug' => 'matcha-oat-latte',
                        'name' => 'Matcha Oat Latte',
                        'product_type' => ProductType::Menu,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'MENU-MATCHA-OAT',
                        'variant_name' => 'Regular Ice',
                        'unit' => ProductUnit::Pcs,
                        'cost_price' => '11000.0000',
                        'selling_price' => '28000.0000',
                    ],
                    [
                        'category_name' => 'Biji Kopi & Merchandise',
                        'category_type' => CategoryType::Product,
                        'slug' => 'biji-kopi-gayo-250g',
                        'name' => 'Biji Kopi Gayo Single Origin 250g',
                        'product_type' => ProductType::Goods,
                        'track_stock' => true,
                        'show_on_web' => true,
                        'sku' => 'KFE-GAYO-250',
                        'variant_name' => 'Whole Bean 250g',
                        'barcode' => '8992003004001',
                        'unit' => ProductUnit::Pcs,
                        'cost_price' => '55000.0000',
                        'selling_price' => '85000.0000',
                        'opening_stock' => '30.00',
                    ],
                ],
                'vouchers' => [
                    [
                        'code' => 'NGOPI10',
                        'discount_type' => DiscountType::Percent,
                        'discount_value' => '10.0000',
                        'min_order_amount' => '40000.0000',
                        'quota' => 100,
                    ],
                ],
            ],
            'gaya-studio' => [
                'branch' => [
                    'name' => 'Gaya Studio - Barbershop & Salon',
                    'address' => 'Jl. Cipete Raya No. 31, Jakarta Selatan',
                    'phone' => '0215550901',
                ],
                'contacts' => [
                    [
                        'code' => 'MEM-SALON-01',
                        'name' => 'Reza Mahendra',
                        'email' => 'reza.salon@example.com',
                        'phone' => '081344441111',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                    ],
                    [
                        'code' => 'CUST-SALON-02',
                        'name' => 'Kevin Anggara',
                        'email' => 'kevin.salon@example.com',
                        'phone' => '081344442222',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => false,
                    ],
                ],
                'products' => [
                    [
                        'category_name' => 'Layanan Grooming',
                        'category_type' => CategoryType::Service,
                        'slug' => 'gentleman-haircut-wash',
                        'name' => 'Gentleman Haircut & Wash',
                        'product_type' => ProductType::Service,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'SLN-HAIRCUT-01',
                        'variant_name' => 'Master Stylist',
                        'unit' => ProductUnit::Pcs,
                        'cost_price' => '15000.0000',
                        'selling_price' => '75000.0000',
                    ],
                    [
                        'category_name' => 'Layanan Grooming',
                        'category_type' => CategoryType::Service,
                        'slug' => 'beard-trim-hot-towel',
                        'name' => 'Beard Trim & Hot Towel',
                        'product_type' => ProductType::Service,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'SLN-BEARD-01',
                        'variant_name' => 'Standard Treatment',
                        'unit' => ProductUnit::Pcs,
                        'cost_price' => '10000.0000',
                        'selling_price' => '45000.0000',
                    ],
                    [
                        'category_name' => 'Paket Member Grooming',
                        'category_type' => CategoryType::Membership,
                        'slug' => 'paket-grooming-5x-kunjungan',
                        'name' => 'Paket Member Grooming 5x Kunjungan',
                        'product_type' => ProductType::Membership,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'SLN-MEMBER-05',
                        'variant_name' => '5x Haircut Kuota',
                        'unit' => ProductUnit::Visit,
                        'cost_price' => '0.0000',
                        'selling_price' => '275000.0000',
                    ],
                ],
                'vouchers' => [
                    [
                        'code' => 'GAYA15',
                        'discount_type' => DiscountType::Fixed,
                        'discount_value' => '15000.0000',
                        'min_order_amount' => '70000.0000',
                        'quota' => 40,
                    ],
                ],
            ],
            'nusantara-group' => [
                'branch' => [
                    'name' => 'Nusantara Group - Flagship Hub',
                    'address' => 'Jl. Jend. Gatot Subroto Kav. 52, Jakarta Selatan',
                    'phone' => '0215551010',
                ],
                'contacts' => [
                    [
                        'code' => 'ENT-CUST-01',
                        'name' => 'Ibu Ratna Sari',
                        'email' => 'ratna.enterprise@example.com',
                        'phone' => '081310101010',
                        'is_customer' => true,
                        'is_vendor' => false,
                        'is_member' => true,
                    ],
                    [
                        'code' => 'ENT-VEND-01',
                        'name' => 'PT Supply Nasional Terpadu',
                        'email' => 'supply@nasionalterpadu.test',
                        'phone' => '0215551099',
                        'is_customer' => false,
                        'is_vendor' => true,
                        'is_member' => false,
                    ],
                ],
                'products' => [
                    [
                        'category_name' => 'Nusantara Cafe Menu',
                        'category_type' => CategoryType::Menu,
                        'slug' => 'nusantara-signature-latte',
                        'name' => 'Nusantara Signature Latte',
                        'product_type' => ProductType::Menu,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'ENT-MENU-LATTE',
                        'variant_name' => 'Signature Cup',
                        'unit' => ProductUnit::Pcs,
                        'cost_price' => '10000.0000',
                        'selling_price' => '30000.0000',
                    ],
                    [
                        'category_name' => 'Nusantara Retail Goods',
                        'category_type' => CategoryType::Product,
                        'slug' => 'tumbler-nusantara-stainless',
                        'name' => 'Tumbler Nusantara Stainless',
                        'product_type' => ProductType::Goods,
                        'track_stock' => true,
                        'show_on_web' => true,
                        'sku' => 'ENT-GOODS-TMB',
                        'variant_name' => '500ml Matte Black',
                        'barcode' => '8993004005001',
                        'unit' => ProductUnit::Pcs,
                        'cost_price' => '60000.0000',
                        'selling_price' => '110000.0000',
                        'opening_stock' => '25.00',
                    ],
                    [
                        'category_name' => 'Nusantara Laundry Care',
                        'category_type' => CategoryType::Service,
                        'slug' => 'laundry-express-nusantara',
                        'name' => 'Laundry Express Nusantara',
                        'product_type' => ProductType::Service,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'ENT-LND-EXP',
                        'variant_name' => 'Kiloan Express',
                        'unit' => ProductUnit::Kg,
                        'cost_price' => '3500.0000',
                        'selling_price' => '12000.0000',
                    ],
                    [
                        'category_name' => 'Nusantara Club Membership',
                        'category_type' => CategoryType::Membership,
                        'slug' => 'nusantara-club-pass',
                        'name' => 'Nusantara Club All-Access',
                        'product_type' => ProductType::Membership,
                        'track_stock' => false,
                        'show_on_web' => true,
                        'sku' => 'ENT-MEM-CLUB',
                        'variant_name' => '30 Hari Eksekutif',
                        'unit' => ProductUnit::Paket,
                        'cost_price' => '0.0000',
                        'selling_price' => '500000.0000',
                    ],
                ],
                'vouchers' => [
                    [
                        'code' => 'NUSANTARA10',
                        'discount_type' => DiscountType::Percent,
                        'discount_value' => '10.0000',
                        'min_order_amount' => '50000.0000',
                        'quota' => 200,
                    ],
                ],
            ],
        ];
    }
}
