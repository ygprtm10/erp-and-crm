<?php

declare(strict_types=1);

namespace Modules\Web\Tests\Unit;

use App\Models\Company;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Modules\Core\Enums\CategoryType;
use Modules\Core\Enums\DiscountType;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Category;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductDiscount;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\Voucher;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Models\SaasModule;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Web\Enums\WebAccentColor;
use Modules\Web\Models\WebSite;
use Modules\Web\Services\PublicStorefrontService;
use Tests\TestCase;

/**
 * Unit and integration tests verifying storefront resolution, discounted catalog retrieval, and web order checkout.
 */
class PublicStorefrontServiceTest extends TestCase
{
    use RefreshDatabase;

    private PublicStorefrontService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SaasModuleSeeder::class);
        $this->service = app(PublicStorefrontService::class);
    }

    /**
     * Ensure published company with active web module resolves cleanly with its webSite relation.
     */
    public function test_resolve_published_company_succeeds_for_active_web_tenant_with_published_site(): void
    {
        $company = $this->createWebCompany('toko-web-ok', activateWeb: true, isPublished: true);

        $resolved = $this->service->resolvePublishedCompany('toko-web-ok');

        $this->assertSame($company->getKey(), $resolved->getKey());
        $this->assertInstanceOf(WebSite::class, $resolved->webSite);
        $this->assertTrue($resolved->webSite->is_published);
    }

    /**
     * Ensure companies without web module, draft sites, or unknown slugs fail with ModelNotFoundException.
     */
    public function test_resolve_published_company_fails_for_draft_site_or_tenant_without_web_module(): void
    {
        $this->createWebCompany('gym-sehat-no-web', activateWeb: false, isPublished: true);
        $this->createWebCompany('toko-draft-site', activateWeb: true, isPublished: false);

        $missingModuleFailed = false;
        try {
            $this->service->resolvePublishedCompany('gym-sehat-no-web');
        } catch (ModelNotFoundException) {
            $missingModuleFailed = true;
        }
        $this->assertTrue($missingModuleFailed);

        $draftFailed = false;
        try {
            $this->service->resolvePublishedCompany('toko-draft-site');
        } catch (ModelNotFoundException) {
            $draftFailed = true;
        }
        $this->assertTrue($draftFailed);

        $this->expectException(ModelNotFoundException::class);
        $this->service->resolvePublishedCompany('non-existent-slug');
    }

    /**
     * Ensure catalog products filter by show_on_web, category, search term, and compute effective Core discounts.
     */
    public function test_get_catalog_products_returns_web_visible_products_with_effective_pricing(): void
    {
        $company = $this->createWebCompany('toko-katalog', activateWeb: true, isPublished: true);
        $otherCompany = $this->createWebCompany('toko-lain', activateWeb: true, isPublished: true);

        $catRetail = Category::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'name' => 'Kopi',
            'type' => CategoryType::Product,
        ]);

        $webProduct = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'category_id' => $catRetail->getKey(),
            'name' => 'Kopi Gayo 250g',
            'slug' => 'kopi-gayo',
            'type' => ProductType::Goods,
            'track_stock' => true,
            'show_on_web' => true,
        ]);

        $activeVariant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_id' => $webProduct->getKey(),
            'name' => 'Whole Bean',
            'sku' => 'GAYO-WB',
            'unit' => ProductUnit::Pcs,
            'cost_price' => '40000.0000',
            'selling_price' => '80000.0000',
            'is_active' => true,
        ]);

        ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_id' => $webProduct->getKey(),
            'name' => 'Inactive Variant',
            'sku' => 'GAYO-OFF',
            'unit' => ProductUnit::Pcs,
            'cost_price' => '40000.0000',
            'selling_price' => '80000.0000',
            'is_active' => false,
        ]);

        ProductDiscount::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_variant_id' => $activeVariant->getKey(),
            'discount_type' => DiscountType::Percent,
            'discount_value' => '15.0000',
            'is_active' => true,
        ]);

        $hiddenProduct = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'category_id' => $catRetail->getKey(),
            'name' => 'Produk Internal',
            'slug' => 'internal-only',
            'type' => ProductType::Goods,
            'track_stock' => false,
            'show_on_web' => false,
        ]);

        ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_id' => $hiddenProduct->getKey(),
            'name' => 'Internal',
            'sku' => 'INT-01',
            'unit' => ProductUnit::Pcs,
            'cost_price' => '10000.0000',
            'selling_price' => '20000.0000',
            'is_active' => true,
        ]);

        $otherProduct = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $otherCompany->getKey(),
            'name' => 'Produk Tetangga',
            'slug' => 'produk-tetangga',
            'type' => ProductType::Goods,
            'track_stock' => false,
            'show_on_web' => true,
        ]);
        ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $otherCompany->getKey(),
            'product_id' => $otherProduct->getKey(),
            'name' => 'Default',
            'sku' => 'OTHER-01',
            'unit' => ProductUnit::Pcs,
            'cost_price' => '10000.0000',
            'selling_price' => '25000.0000',
            'is_active' => true,
        ]);

        $catalog = $this->service->getCatalogProducts($company, $catRetail->getKey(), 'Gayo');

        $this->assertCount(1, $catalog);
        $this->assertSame($webProduct->getKey(), $catalog->first()->product->getKey());
        $this->assertCount(1, $catalog->first()->variants);
        $this->assertSame('80000.0000', $catalog->first()->variants->first()->pricing->basePrice);
        $this->assertSame('12000.0000', $catalog->first()->variants->first()->pricing->discountAmount);
        $this->assertSame('68000.0000', $catalog->first()->variants->first()->pricing->finalPrice);
    }

    /**
     * Ensure placing a public web order upserts CRM contact, applies discount, voucher, and tax with bcmath precision.
     */
    public function test_place_public_web_order_creates_web_order_with_contact_and_exact_totals(): void
    {
        $company = $this->createWebCompany('toko-checkout', activateWeb: true, isPublished: true, taxRate: '11.00');
        $branch = Branch::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => 'MAIN',
            'name' => 'Cabang Utama',
            'is_main' => true,
        ]);

        $product = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'name' => 'Matcha Powder',
            'slug' => 'matcha-powder',
            'type' => ProductType::Goods,
            'track_stock' => true,
            'show_on_web' => true,
        ]);
        $variant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_id' => $product->getKey(),
            'name' => '100g',
            'sku' => 'MTC-100',
            'unit' => ProductUnit::Pcs,
            'cost_price' => '50000.0000',
            'selling_price' => '100000.0000',
            'is_active' => true,
        ]);

        ProductDiscount::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_variant_id' => $variant->getKey(),
            'discount_type' => DiscountType::Fixed,
            'discount_value' => '10000.0000',
            'is_active' => true,
        ]);

        Voucher::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => 'WEB20K',
            'discount_type' => DiscountType::Fixed,
            'discount_value' => '20000.0000',
            'min_order_amount' => '100000.0000',
            'quota' => 10,
            'used_count' => 0,
        ]);

        /** 2 x 100,000 = 200,000 gross; item discount = 20,000 -> net items 180,000; voucher = 20,000 -> taxable 160,000; 11% tax = 17,600 -> grand 177,600. */
        $order = $this->service->placePublicWebOrder(
            company: $company,
            customerData: [
                'name' => 'Rina Wijaya',
                'phone' => '081299990000',
                'email' => 'rina@example.com',
                'address' => 'Jl. Melati No. 5',
            ],
            items: [
                ['product_variant_id' => $variant->getKey(), 'qty' => '2.00'],
            ],
            voucherCode: 'WEB20K',
            notes: 'Tolong bungkus rapi',
        );

        $this->assertSame(OrderChannel::Web, $order->channel);
        $this->assertSame(OrderStatus::Pending, $order->order_status);
        $this->assertSame($branch->getKey(), $order->branch_id);
        $this->assertSame('200000.0000', $order->subtotal);
        $this->assertSame('40000.0000', $order->discount_total);
        $this->assertSame('17600.0000', $order->tax_total);
        $this->assertSame('177600.0000', $order->grand_total);

        $contact = Contact::query()->withoutGlobalScope('company')->find($order->contact_id);
        $this->assertInstanceOf(Contact::class, $contact);
        $this->assertTrue($contact->is_customer);
        $this->assertSame('081299990000', $contact->phone);
    }

    /**
     * Ensure disabled online ordering, blank customer name, and hidden products are rejected.
     */
    public function test_place_public_web_order_rejects_disabled_online_order_and_invalid_inputs(): void
    {
        $company = $this->createWebCompany('toko-disabled', activateWeb: true, isPublished: true, enableOnlineOrder: false);
        Branch::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => 'MAIN',
            'name' => 'Main',
            'is_main' => true,
        ]);

        $hiddenProduct = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'name' => 'Hidden',
            'slug' => 'hidden',
            'type' => ProductType::Goods,
            'track_stock' => false,
            'show_on_web' => false,
        ]);
        $variant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_id' => $hiddenProduct->getKey(),
            'name' => 'Std',
            'sku' => 'HID-01',
            'unit' => ProductUnit::Pcs,
            'cost_price' => '1000.0000',
            'selling_price' => '5000.0000',
            'is_active' => true,
        ]);

        $disabledRejected = false;
        try {
            $this->service->placePublicWebOrder($company, ['name' => 'Adi'], [['product_variant_id' => $variant->getKey(), 'qty' => '1']]);
        } catch (DomainException) {
            $disabledRejected = true;
        }
        $this->assertTrue($disabledRejected);

        WebSite::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->update(['enable_online_order' => true]);

        $blankNameRejected = false;
        try {
            $this->service->placePublicWebOrder($company, ['name' => '   '], [['product_variant_id' => $variant->getKey(), 'qty' => '1']]);
        } catch (InvalidArgumentException) {
            $blankNameRejected = true;
        }
        $this->assertTrue($blankNameRejected);

        $this->expectException(DomainException::class);
        $this->service->placePublicWebOrder($company, ['name' => 'Adi'], [['product_variant_id' => $variant->getKey(), 'qty' => '1']]);
    }

    /**
     * Create a tenant company with optional Web module entitlement and WebSite configuration.
     */
    private function createWebCompany(
        string $slug,
        bool $activateWeb,
        bool $isPublished,
        bool $enableOnlineOrder = true,
        string $taxRate = '0.00',
    ): Company {
        $company = Company::factory()->create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'business_type' => 'retail',
            'is_active' => true,
        ]);

        CompanySetting::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'currency' => 'IDR',
            'tax_rate' => $taxRate,
            'timezone' => 'Asia/Jakarta',
        ]);

        if ($activateWeb) {
            $webModule = SaasModule::query()->where('slug', 'web')->firstOrFail();
            app(ActivateCompanyModulesAction::class)->execute(
                company: $company,
                moduleIds: [$webModule->getKey()],
                expiresAt: now()->addMonth(),
                status: CompanyModuleStatus::Active,
            );
        }

        WebSite::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'site_title' => $company->name,
            'accent_color' => WebAccentColor::Slate,
            'is_published' => $isPublished,
            'enable_online_order' => $enableOnlineOrder,
            'enable_whatsapp_inquiry' => true,
        ]);

        return $company;
    }
}

