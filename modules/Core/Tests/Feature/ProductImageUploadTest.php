<?php

declare(strict_types=1);

namespace Modules\Core\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Core\Enums\ProductType;
use Modules\Core\Filament\Resources\ProductResource\Pages\CreateProduct;
use Modules\Core\Filament\Resources\ProductResource\Pages\ListProducts;
use Modules\Core\Models\Product;
use Tests\TestCase;

/**
 * Feature tests verifying optional product image upload and initials fallback in ProductResource.
 */
class ProductImageUploadTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure a tenant can create a product without uploading an image and see initials in the table.
     */
    public function test_product_can_be_created_without_image_and_displays_initials_in_table(): void
    {
        /** Arrange seeded Toko Maju tenant and authenticated owner. */
        $this->seed(DatabaseSeeder::class);

        $owner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        /** Act by submitting CreateProduct form with image_path omitted. */
        Livewire::test(CreateProduct::class)
            ->fillForm([
                'name' => 'Beras Pandan',
                'slug' => 'beras-pandan',
                'type' => ProductType::Goods->value,
                'track_stock' => true,
                'show_on_web' => false,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $product = Product::query()->where('slug', 'beras-pandan')->firstOrFail();

        /** Assert null image_path and BP initials rendered in ListProducts table. */
        $this->assertNull($product->image_path);
        $this->assertNull($product->getImageUrl());
        $this->assertSame('BP', $product->getInitials());

        Livewire::test(ListProducts::class)
            ->assertCanSeeTableRecords([$product])
            ->assertSee('BP');
    }

    /**
     * Ensure a tenant can upload an optional product image stored on the public disk.
     */
    public function test_product_can_be_created_with_uploaded_image_on_public_disk(): void
    {
        /** Arrange fake public disk and seeded Toko Maju owner. */
        $this->seed(DatabaseSeeder::class);
        Storage::fake('public');

        $owner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        $fakeImage = UploadedFile::fake()->image('kopi.jpg', 400, 400);

        /** Act by creating a product with an uploaded JPEG image. */
        Livewire::test(CreateProduct::class)
            ->fillForm([
                'name' => 'Kopi Gayo',
                'slug' => 'kopi-gayo',
                'type' => ProductType::Goods->value,
                'track_stock' => true,
                'show_on_web' => true,
                'image_path' => $fakeImage,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $product = Product::query()->where('slug', 'kopi-gayo')->firstOrFail();

        /** Assert image file is persisted on public disk under products/ directory. */
        $this->assertNotNull($product->image_path);
        $this->assertStringStartsWith('products/', (string) $product->image_path);
        Storage::disk('public')->assertExists((string) $product->image_path);

        Livewire::test(ListProducts::class)
            ->assertCanSeeTableRecords([$product])
            ->assertSee($product->getImageUrl());
    }

    /**
     * Ensure non-image files uploaded to image_path fail validation cleanly.
     */
    public function test_product_rejects_non_image_file_upload(): void
    {
        /** Arrange fake public disk and seeded owner. */
        $this->seed(DatabaseSeeder::class);
        Storage::fake('public');

        $owner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        $invalidFile = UploadedFile::fake()->create('catalog.pdf', 100, 'application/pdf');

        /** Act and assert validation error on image_path. */
        Livewire::test(CreateProduct::class)
            ->fillForm([
                'name' => 'Produk Invalid',
                'slug' => 'produk-invalid',
                'type' => ProductType::Goods->value,
                'track_stock' => true,
                'show_on_web' => false,
                'image_path' => $invalidFile,
            ])
            ->call('create')
            ->assertHasFormErrors(['image_path']);
    }
}

