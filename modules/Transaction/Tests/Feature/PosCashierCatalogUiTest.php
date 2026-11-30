<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Core\Enums\CategoryType;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Category;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Filament\Pages\PosCashierPage;
use Modules\Transaction\Models\Order;
use Tests\TestCase;

/**
 * Feature tests verifying PosCashierPage visual presentation, initials/images, stock formatting, and category filters.
 */
class PosCashierCatalogUiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure products without images render two-letter initials, clean stock labels, and non-duplicated variant names.
     */
    public function test_pos_cashier_renders_initials_for_imageless_product_and_formats_stock_cleanly(): void
    {
        /** Arrange seeded Toko Maju with Kopi Arabika (50.00 pcs) and a fractional-kg product without image. */
        $this->seed(DatabaseSeeder::class);

        $owner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();

        $berasProduct = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'name' => 'Beras Pandan',
            'slug' => 'beras-pandan',
            'type' => ProductType::Goods,
            'track_stock' => true,
            'show_on_web' => false,
            'image_path' => null,
        ]);

        $berasVariant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'product_id' => $berasProduct->getKey(),
            'name' => 'Beras Pandan',
            'sku' => 'BRS-PND-01',
            'unit' => ProductUnit::Kg,
            'cost_price' => '12000.0000',
            'selling_price' => '16000.0000',
            'is_active' => true,
        ]);

        InventoryStock::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'branch_id' => $branch->getKey(),
            'product_variant_id' => $berasVariant->getKey(),
            'quantity' => '3.50',
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('pos'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        /** Act by mounting PosCashierPage. */
        $component = Livewire::test(PosCashierPage::class);

        /** Assert rendered HTML displays initials (KA, BP) and clean stock labels (50 pcs, 3,5 kg). */
        $component
            ->assertOk()
            ->assertSee('KA')
            ->assertSee('BP')
            ->assertSee('50 pcs')
            ->assertSee('3,5 kg')
            ->assertDontSee('50.00 pcs');

        /** Assert structured catalogItems omits duplicate variant_name when identical to product_name. */
        $catalog = collect($component->get('catalogItems'));
        $berasItem = $catalog->firstWhere('variant_id', $berasVariant->getKey());

        $this->assertIsArray($berasItem);
        $this->assertSame('Beras Pandan', $berasItem['product_name']);
        $this->assertSame('', $berasItem['variant_name']);
        $this->assertNull($berasItem['image_url']);
        $this->assertSame('BP', $berasItem['initials']);
        $this->assertTrue($berasItem['is_low_stock']);
        $this->assertFalse($berasItem['is_out_of_stock']);
    }

    /**
     * Ensure products with an uploaded image render their public storage URL instead of initials.
     */
    public function test_pos_cashier_renders_image_url_when_product_has_uploaded_image(): void
    {
        /** Arrange fake public disk and assign an image_path to the seeded Kopi Arabika product. */
        $this->seed(DatabaseSeeder::class);
        Storage::fake('public');

        $owner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $kopiProduct = Product::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('name', 'like', 'Kopi Arabika%')
            ->firstOrFail();

        $kopiProduct->update(['image_path' => 'products/kopi-arabika.jpg']);
        $expectedUrl = Storage::disk('public')->url('products/kopi-arabika.jpg');

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('pos'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        /** Act and assert public URL appears in catalogItems and rendered markup. */
        $component = Livewire::test(PosCashierPage::class)
            ->assertSee($expectedUrl);

        $kopiItem = collect($component->get('catalogItems'))
            ->firstWhere('product_name', $kopiProduct->name);

        $this->assertIsArray($kopiItem);
        $this->assertSame($expectedUrl, $kopiItem['image_url']);
    }

    /**
     * Ensure category filter pills filter catalog items accurately and reset cleanly when selecting Semua.
     */
    public function test_pos_cashier_category_filter_scopes_catalog_items_and_resets(): void
    {
        /** Arrange seeded Toko Maju plus a dedicated Snacks category product. */
        $this->seed(DatabaseSeeder::class);

        $owner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();

        $snackCategory = Category::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'name' => 'Camilan',
            'type' => CategoryType::Product,
        ]);

        $snackProduct = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'category_id' => $snackCategory->getKey(),
            'name' => 'Keripik Pisang',
            'slug' => 'keripik-pisang',
            'type' => ProductType::Goods,
            'track_stock' => true,
            'show_on_web' => false,
        ]);

        $snackVariant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'product_id' => $snackProduct->getKey(),
            'name' => 'Original 100g',
            'sku' => 'SNK-KRP-100',
            'unit' => ProductUnit::Pcs,
            'cost_price' => '8000.0000',
            'selling_price' => '15000.0000',
            'is_active' => true,
        ]);

        InventoryStock::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'branch_id' => $branch->getKey(),
            'product_variant_id' => $snackVariant->getKey(),
            'quantity' => '20.00',
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('pos'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        /** Act by filtering to Camilan category, then resetting to Semua (null). */
        $component = Livewire::test(PosCashierPage::class)
            ->assertSee('Keripik Pisang')
            ->assertSee('Kopi Arabika')
            ->call('selectCategory', $snackCategory->getKey())
            ->assertSet('selectedCategoryId', $snackCategory->getKey());

        $filteredNames = collect($component->get('catalogItems'))->pluck('product_name')->all();
        $this->assertSame(['Keripik Pisang'], $filteredNames);

        $component->call('selectCategory', null)
            ->assertSet('selectedCategoryId', null);

        $allNames = collect($component->get('catalogItems'))->pluck('product_name')->all();
        $this->assertContains('Keripik Pisang', $allNames);
        $this->assertContains('Kopi Arabika 250g', $allNames);
    }

    /**
     * Ensure cart item thumbnails render and cash checkout continues to complete without regression.
     */
    public function test_pos_cashier_cart_and_checkout_work_without_regression(): void
    {
        /** Arrange seeded Toko Maju with active open shift and Kopi Arabika variant. */
        $this->seed(DatabaseSeeder::class);

        $owner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $variant = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('sku', 'KOPI-ARB-250')
            ->firstOrFail();

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('pos'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        /** Act by adding item to cart, checking cartSummary structure, and checking out via Cash. */
        $component = Livewire::test(PosCashierPage::class)
            ->call('addToCart', $variant->getKey());

        $cartSummary = $component->get('cartSummary');
        $this->assertTrue($cartSummary['has_items']);
        $this->assertSame('KA', $cartSummary['items'][0]['initials']);
        $this->assertNull($cartSummary['items'][0]['image_url']);

        $component
            ->set('paymentMethod', PaymentMethod::Cash->value)
            ->call('checkout')
            ->assertSet('cart', []);

        $latestOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(PaymentStatus::Paid, $latestOrder->payment_status);
    }

    /**
     * Ensure pcs cart items use whole-number stepper controls, clamp at 1, respect branch stock, and reject decimals.
     */
    public function test_pos_cashier_pcs_stepper_increments_decrements_respects_stock_and_renders_disabled_integer(): void
    {
        /** Arrange Toko Maju with a pcs variant having branch stock of 2.00. */
        $this->seed(DatabaseSeeder::class);

        $owner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $variant = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('sku', 'KOPI-ARB-250')
            ->firstOrFail();

        InventoryStock::query()
            ->withoutGlobalScope('company')
            ->where('branch_id', $branch->getKey())
            ->where('product_variant_id', $variant->getKey())
            ->update(['quantity' => '2.00']);

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('pos'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        /** Act 1: Add pcs item and verify disabled integer input ("1") renders without step="0.01". */
        $component = Livewire::test(PosCashierPage::class)
            ->call('addToCart', $variant->getKey());

        $summary = $component->get('cartSummary');
        $this->assertFalse($summary['items'][0]['allows_decimal']);
        $this->assertSame('1', $summary['items'][0]['qty_display']);
        $this->assertFalse($summary['items'][0]['can_decrement']);
        $this->assertTrue($summary['items'][0]['can_increment']);

        $component
            ->assertSeeHtml('type="text"')
            ->assertSeeHtml('value="1"')
            ->assertSeeHtml('disabled')
            ->assertDontSeeHtml('step="0.01"')
            ->assertDontSee('1,00');

        /** Act 2: Decrement at 1 must remain at 1 because explicit remove button exists. */
        $component->call('decrementCartItem', $variant->getKey());
        $this->assertSame('1.00', $component->get('cart')[$variant->getKey()]['qty']);

        /** Act 3: Increment from 1 to 2 succeeds and hits branch stock limit (can_increment = false). */
        $component->call('incrementCartItem', $variant->getKey());
        $summaryAfterIncrement = $component->get('cartSummary');
        $this->assertSame('2.00', $component->get('cart')[$variant->getKey()]['qty']);
        $this->assertSame('2', $summaryAfterIncrement['items'][0]['qty_display']);
        $this->assertTrue($summaryAfterIncrement['items'][0]['can_decrement']);
        $this->assertFalse($summaryAfterIncrement['items'][0]['can_increment']);

        /** Act 4: Further increment beyond stock 2.00 is rejected cleanly. */
        $component->call('incrementCartItem', $variant->getKey());
        $this->assertSame('2.00', $component->get('cart')[$variant->getKey()]['qty']);

        /** Act 5: Decrement from 2 to 1 returns to integer 1, and fractional update 1.03 is forced to integer 1. */
        $component->call('decrementCartItem', $variant->getKey());
        $this->assertSame('1.00', $component->get('cart')[$variant->getKey()]['qty']);

        $component->call('updateCartItemQuantity', $variant->getKey(), '1.03');
        $this->assertSame('1.00', $component->get('cart')[$variant->getKey()]['qty']);
        $this->assertSame('1', $component->get('cartSummary')['items'][0]['qty_display']);
    }

    /**
     * Ensure weight/decimal unit products (kg) still accept decimal quantities such as 2.50 without regression.
     */
    public function test_pos_cashier_allows_decimal_quantities_for_weight_units(): void
    {
        /** Arrange Toko Maju with a kg product variant having 10.00 kg stock. */
        $this->seed(DatabaseSeeder::class);

        $owner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();

        $kgProduct = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'name' => 'Gula Pasir Curah',
            'slug' => 'gula-pasir-curah',
            'type' => ProductType::Goods,
            'track_stock' => true,
            'show_on_web' => false,
        ]);

        $kgVariant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'product_id' => $kgProduct->getKey(),
            'name' => 'Curah Kiloan',
            'sku' => 'GULA-KG-01',
            'unit' => ProductUnit::Kg,
            'cost_price' => '12000.0000',
            'selling_price' => '16000.0000',
            'is_active' => true,
        ]);

        InventoryStock::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'branch_id' => $branch->getKey(),
            'product_variant_id' => $kgVariant->getKey(),
            'quantity' => '10.00',
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('pos'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        /** Act by adding kg product and updating quantity to 2.50 kg. */
        $component = Livewire::test(PosCashierPage::class)
            ->call('addToCart', $kgVariant->getKey())
            ->call('updateCartItemQuantity', $kgVariant->getKey(), '2.50');

        $summary = $component->get('cartSummary');

        /** Assert decimal flag, clean qty_display, exact bcmath subtotal, and step="0.01" input. */
        $this->assertTrue($summary['items'][0]['allows_decimal']);
        $this->assertSame('2.50', $component->get('cart')[$kgVariant->getKey()]['qty']);
        $this->assertSame('2.5', $summary['items'][0]['qty_display']);
        $this->assertSame('Rp 40.000,00', $summary['items'][0]['formatted_subtotal']);

        $component
            ->assertSeeHtml('step="0.01"')
            ->assertSeeHtml('value="2.5"');
    }
}

