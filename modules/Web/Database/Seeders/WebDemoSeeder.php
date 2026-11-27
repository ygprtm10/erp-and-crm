<?php

declare(strict_types=1);

namespace Modules\Web\Database\Seeders;

use App\Models\Company;
use Illuminate\Database\Seeder;
use Modules\Core\Enums\CategoryType;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Category;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Models\SaasModule;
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
 * Idempotently seeds Web storefront, QR self-order, KDS, and Laundry demo data strictly for Toko Maju.
 */
class WebDemoSeeder extends Seeder
{
    /**
     * Run the database seeds in local/testing environments.
     */
    public function run(): void
    {
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->first();

        if (! $tokoMaju instanceof Company) {
            return;
        }

        $this->activateWebModules($tokoMaju);
        $this->seedStorefront($tokoMaju);

        $mainBranch = Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->orderByDesc('is_main')
            ->orderBy('id')
            ->first();

        if (! $mainBranch instanceof Branch) {
            return;
        }

        $variants = $this->seedCatalogProducts($tokoMaju);

        $laundryService = app(LaundryOperationsService::class);
        $laundryService->seedDefaultStages($tokoMaju);

        $this->seedQrOrderDemo($tokoMaju, $mainBranch, $variants['menu']);
        $this->seedLaundryDemo($tokoMaju, $mainBranch, $variants['laundry'], $laundryService);
    }

    /**
     * Activate web, qr_order, and laundry modules exclusively for Toko Maju without touching Gym Sehat.
     */
    private function activateWebModules(Company $company): void
    {
        $moduleIds = SaasModule::query()
            ->whereIn('slug', ['web', 'qr_order', 'laundry'])
            ->pluck('id')
            ->all();

        if ($moduleIds === []) {
            return;
        }

        app(ActivateCompanyModulesAction::class)->execute(
            company: $company,
            moduleIds: $moduleIds,
            expiresAt: now()->addYear(),
            status: CompanyModuleStatus::Active,
        );
    }

    /**
     * Seed published website profile and two promotional banners for Toko Maju.
     */
    private function seedStorefront(Company $company): void
    {
        WebSite::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $company->getKey()],
                [
                    'site_title' => 'Toko Maju & Cafe',
                    'tagline' => 'Kopi Pilihan, Menu Segar & Layanan Laundry Terpadu',
                    'about_text' => 'Toko Maju menghadirkan kopi nusantara berkualitas, sajian kafe harian, dan layanan laundry kiloan yang terpantau secara transparan.',
                    'accent_color' => WebAccentColor::Slate,
                    'whatsapp_number' => '6281234567890',
                    'instagram_url' => 'https://instagram.com/tokomaju.id',
                    'address_display' => 'Jl. Sudirman No. 10, Jakarta Pusat',
                    'opening_hours' => 'Senin - Minggu, 08:00 - 22:00 WIB',
                    'meta_description' => 'Belanja online, pesan menu via QR meja, dan lacak status laundry di Toko Maju.',
                    'is_published' => true,
                    'enable_online_order' => true,
                    'enable_whatsapp_inquiry' => true,
                ],
            );

        $banners = [
            [
                'title' => 'Promo Kopi Arabika & Menu Kafe',
                'subtitle' => 'Pesan langsung dari katalog online atau scan QR di meja Anda.',
                'cta_label' => 'Lihat Katalog',
                'cta_url' => '#katalog',
                'sort_order' => 1,
            ],
            [
                'title' => 'Laundry Kiloan Cepat & Terpantau',
                'subtitle' => 'Pantau progres pencucian hingga lokasi rak pengambilan secara real-time.',
                'cta_label' => 'Lacak Laundry',
                'cta_url' => '#lacak-laundry',
                'sort_order' => 2,
            ],
        ];

        foreach ($banners as $banner) {
            WebBanner::query()
                ->withoutGlobalScope('company')
                ->updateOrCreate(
                    [
                        'company_id' => $company->getKey(),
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

    /**
     * Ensure Toko Maju has published goods, menu, and laundry service catalog items.
     *
     * @return array{menu: ProductVariant, laundry: ProductVariant}
     */
    private function seedCatalogProducts(Company $company): array
    {
        $companyId = (int) $company->getKey();

        Product::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('slug', 'kopi-arabika-250g')
            ->update(['show_on_web' => true]);

        $menuCategory = Category::query()
            ->withoutGlobalScope('company')
            ->firstOrCreate([
                'company_id' => $companyId,
                'name' => 'Minuman & Kafe',
                'type' => CategoryType::Menu,
            ]);

        $menuProduct = Product::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'slug' => 'es-kopi-susu-gula-aren'],
                [
                    'category_id' => $menuCategory->getKey(),
                    'name' => 'Es Kopi Susu Gula Aren',
                    'type' => ProductType::Menu,
                    'track_stock' => false,
                    'show_on_web' => true,
                ],
            );

        $menuVariant = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'sku' => 'MENU-KOPI-SUSU'],
                [
                    'product_id' => $menuProduct->getKey(),
                    'name' => 'Regular Ice',
                    'unit' => ProductUnit::Pcs,
                    'cost_price' => '8000.0000',
                    'selling_price' => '22000.0000',
                    'is_active' => true,
                ],
            );

        $laundryCategory = Category::query()
            ->withoutGlobalScope('company')
            ->firstOrCreate([
                'company_id' => $companyId,
                'name' => 'Layanan Laundry',
                'type' => CategoryType::Service,
            ]);

        $laundryProduct = Product::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'slug' => 'cuci-komplit-kiloan'],
                [
                    'category_id' => $laundryCategory->getKey(),
                    'name' => 'Cuci Komplit Kiloan',
                    'type' => ProductType::Service,
                    'track_stock' => false,
                    'show_on_web' => true,
                ],
            );

        $laundryVariant = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                ['company_id' => $companyId, 'sku' => 'LND-CUCI-KOMPLIT'],
                [
                    'product_id' => $laundryProduct->getKey(),
                    'name' => 'Reguler 2 Hari',
                    'unit' => ProductUnit::Kg,
                    'cost_price' => '2500.0000',
                    'selling_price' => '8000.0000',
                    'is_active' => true,
                ],
            );

        return [
            'menu' => $menuVariant,
            'laundry' => $laundryVariant,
        ];
    }

    /**
     * Seed a deterministic QR table and an initial queued KDS order for Toko Maju.
     */
    private function seedQrOrderDemo(Company $company, Branch $branch, ProductVariant $menuVariant): void
    {
        $table = PosTable::query()
            ->withoutGlobalScope('company')
            ->updateOrCreate(
                [
                    'company_id' => $company->getKey(),
                    'branch_id' => $branch->getKey(),
                    'table_number' => 'MEJA-01',
                ],
                [
                    'qr_token' => 'qr_demo_meja_01',
                    'capacity' => 4,
                    'status' => PosTableStatus::Available,
                ],
            );

        $existingQrOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('pos_table_id', $table->getKey())
            ->where('channel', OrderChannel::QrOrder->value)
            ->exists();

        if ($existingQrOrder) {
            if ($table->status !== PosTableStatus::Occupied) {
                $table->update(['status' => PosTableStatus::Occupied]);
            }

            return;
        }

        app(QrOrderService::class)->submitTableOrder(
            table: $table,
            items: [
                [
                    'product_variant_id' => $menuVariant->getKey(),
                    'qty' => '2.00',
                    'notes' => 'Less ice',
                ],
            ],
            customerName: 'Tamu Meja 01',
            notes: 'Demo QR Order untuk layar dapur KDS',
        );
    }

    /**
     * Seed one decimal kiloan laundry order with rack placement and active washing stage for Toko Maju.
     */
    private function seedLaundryDemo(
        Company $company,
        Branch $branch,
        ProductVariant $laundryVariant,
        LaundryOperationsService $laundryService,
    ): void {
        $existingLaundryOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('channel', OrderChannel::Laundry->value)
            ->exists();

        if ($existingLaundryOrder) {
            return;
        }

        $customer = Contact::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('is_customer', true)
            ->orderBy('id')
            ->first();

        if (! $customer instanceof Contact) {
            return;
        }

        $order = $laundryService->createLaundryOrder(
            company: $company,
            branchId: (int) $branch->getKey(),
            contactId: (int) $customer->getKey(),
            items: [
                [
                    'product_variant_id' => $laundryVariant->getKey(),
                    'qty' => '3.50',
                    'notes' => 'Pisahkan pakaian putih',
                ],
            ],
            estimatedReadyAt: now()->addDays(2),
            notes: 'Demo order laundry kiloan Toko Maju',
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

