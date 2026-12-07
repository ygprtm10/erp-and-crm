<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Core\Enums\ProductType;
use Modules\Core\Filament\Resources\ProductResource\Pages\CreateProduct;
use Modules\Core\Filament\Resources\ProductResource\Pages\EditProduct;
use Modules\Core\Filament\Resources\ProductResource\Pages\ListProducts;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\CreateOrder;
use Modules\Transaction\Models\Order;
use Tests\TestCase;

/**
 * Anti-regression audit verifying Kledo-aligned Filament sidebar navigation and 404 removal of non-Kledo routes.
 */
class SidebarNavigationAuditTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Filament tenant and panel context after each test case.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);

        parent::tearDown();
    }

    /**
     * Ensure Elite tenants (Rusunawa Sejahtera & Toko Maju) display the exact Kledo sidebar hierarchy and live /pos & /pay access.
     */
    public function test_elite_tenants_display_exact_kledo_sidebar_and_working_app_pos_pay_panels(): void
    {
        /** Arrange seeded demo data and Rusunawa Sejahtera Elite owner. */
        $this->seed(DatabaseSeeder::class);

        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();

        /** Act by authenticating and requesting /app/rusunawa-sejahtera to resolve live Filament navigation. */
        $this->actingAs($rusunawaOwner)
            ->get('/app/'.$rusunawa->slug)
            ->assertOk();

        $navigation = $this->extractNavigationMap(Filament::getNavigation());

        /** Assert exact Kledo navigation groups and ordered Indonesian labels. */
        $expectedGroups = [
            'Penjualan' => ['Penawaran Penjualan', 'Tagihan Penjualan', 'Transaksi Berulang', 'Verifikasi Pembayaran', 'Retur Penjualan'],
            'Pembelian' => ['Pesanan Pembelian', 'Tagihan Pembelian', 'Retur Pembelian'],
            'Kasir POS' => ['Buka Kasir POS', 'Shift Kasir'],
            'Biaya' => ['Biaya & Pengeluaran'],
            'Kas & Bank' => ['Kas & Bank'],
            'Produk & Inventori' => ['Produk & Jasa', 'Kategori', 'Stok & Inventori', 'Penyesuaian Stok', 'Cabang & Gudang', 'Voucher & Promo'],
            'Kontak' => ['Kontak'],
            'Akuntansi & Laporan' => ['Daftar Akun (COA)', 'Jurnal Umum', 'Laporan Keuangan'],
            'Langganan & Pengaturan' => ['Paket & Modul Aktif', 'Pengaturan Perusahaan', 'Rekening & QRIS Manual', 'Log Notifikasi WhatsApp', 'Tag / Divisi', 'Kelola Staf'],
        ];

        foreach ($expectedGroups as $group => $expectedLabels) {
            $this->assertArrayHasKey($group, $navigation, "Missing navigation group: {$group}");
            $this->assertSame($expectedLabels, array_keys($navigation[$group]), "Mismatch in group: {$group}");
        }

        $this->assertStringEndsWith('/pos/rusunawa-sejahtera', $navigation['Kasir POS']['Buka Kasir POS']);
        $this->assertStringEndsWith('/app/rusunawa-sejahtera/orders', $navigation['Penjualan']['Tagihan Penjualan']);

        /** Assert legacy non-Kledo groups never appear in the sidebar. */
        foreach (['Membership', 'HRIS & Payroll', 'IoT Absensi', 'KPI Karyawan', 'Operasional Laundry', 'Web & Katalog'] as $forbiddenGroup) {
            $this->assertArrayNotHasKey($forbiddenGroup, $navigation);
        }

        /** Assert dedicated /pos panel works for Elite tenant and guest /pay portal works for seeded unpaid invoice. */
        $this->actingAs($rusunawaOwner)
            ->get('/pos/'.$rusunawa->slug)
            ->assertOk();

        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);

        $this->get('/pay/rusunawa-sejahtera/INV-RSN-001')
            ->assertOk()
            ->assertSee('Rusunawa Sejahtera')
            ->assertSee('INV-RSN-001');
    }

    /**
     * Ensure Pro tenant without POS (CV Mandiri Jasa) hides Kasir POS, creates invoices cleanly, and stays blocked from /pos (403).
     */
    public function test_pro_tenant_without_pos_hides_kasir_pos_group_and_stays_blocked_from_pos_routes(): void
    {
        /** Arrange seeded CV Mandiri Jasa (accounting + inventory, without pos). */
        $this->seed(DatabaseSeeder::class);

        $jasaOwner = User::query()->where('email', 'jasa@test.com')->firstOrFail();
        $cvMandiri = Company::query()->where('slug', 'cv-mandiri-jasa')->firstOrFail();

        $this->actingAs($jasaOwner)
            ->get('/app/'.$cvMandiri->slug)
            ->assertOk();

        $navigation = $this->extractNavigationMap(Filament::getNavigation());

        /** Assert Penjualan, Pembelian, Biaya, Kas & Bank, Produk & Inventori, Kontak, Akuntansi & Laporan appear without Kasir POS. */
        $this->assertSame(
            ['Penawaran Penjualan', 'Tagihan Penjualan', 'Transaksi Berulang', 'Verifikasi Pembayaran', 'Retur Penjualan'],
            array_keys($navigation['Penjualan'] ?? []),
        );
        $this->assertSame(
            ['Pesanan Pembelian', 'Tagihan Pembelian', 'Retur Pembelian'],
            array_keys($navigation['Pembelian'] ?? []),
        );
        $this->assertArrayNotHasKey('Kasir POS', $navigation);
        $this->assertSame(['Biaya & Pengeluaran'], array_keys($navigation['Biaya'] ?? []));
        $this->assertSame(['Kas & Bank'], array_keys($navigation['Kas & Bank'] ?? []));
        $this->assertSame(
            ['Produk & Jasa', 'Kategori', 'Stok & Inventori', 'Penyesuaian Stok', 'Cabang & Gudang', 'Voucher & Promo'],
            array_keys($navigation['Produk & Inventori'] ?? []),
        );
        $this->assertSame(['Kontak'], array_keys($navigation['Kontak'] ?? []));
        $this->assertSame(
            ['Daftar Akun (COA)', 'Jurnal Umum', 'Laporan Keuangan'],
            array_keys($navigation['Akuntansi & Laporan'] ?? []),
        );
        $this->assertSame(
            ['Paket & Modul Aktif', 'Pengaturan Perusahaan', 'Rekening & QRIS Manual', 'Log Notifikasi WhatsApp', 'Tag / Divisi', 'Kelola Staf'],
            array_keys($navigation['Langganan & Pengaturan'] ?? []),
        );

        /** Assert core invoice routes return 200 while POS routes return 403 Forbidden. */
        $this->get('/app/'.$cvMandiri->slug.'/orders')->assertOk();
        $this->get('/app/'.$cvMandiri->slug.'/orders/create')->assertOk();
        $this->get('/app/'.$cvMandiri->slug.'/payment-verifications')->assertOk();
        $this->get('/pos/'.$cvMandiri->slug)->assertForbidden();
        $this->get('/app/'.$cvMandiri->slug.'/pos-shifts')->assertForbidden();

        /** Assert CV Mandiri Jasa can create a sales invoice via CreateOrder without a POS shift. */
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($cvMandiri, isQuiet: true);

        $branch = Branch::query()->withoutGlobalScopes()->where('company_id', $cvMandiri->getKey())->firstOrFail();
        $contact = Contact::query()->withoutGlobalScopes()->where('company_id', $cvMandiri->getKey())->where('code', 'CUST-001')->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScopes()->where('company_id', $cvMandiri->getKey())->where('sku', 'JASA-IT-MTN')->firstOrFail();

        Livewire::test(CreateOrder::class)
            ->fillForm([
                'branch_id' => $branch->getKey(),
                'contact_id' => $contact->getKey(),
                'channel' => OrderChannel::Invoice->value,
                'notes' => 'Tagihan audit sidebar CV Mandiri Jasa',
                'items' => [
                    [
                        'product_variant_id' => $variant->getKey(),
                        'qty' => '1.00',
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertTrue(
            Order::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $cvMandiri->getKey())
                ->where('notes', 'Tagihan audit sidebar CV Mandiri Jasa')
                ->exists(),
        );
    }

    /**
     * Ensure removed non-Kledo module routes (Web storefront, Membership, Laundry, QR Tables, KDS, HRIS, IoT, KPI) return 404.
     */
    public function test_removed_non_kledo_module_routes_return_not_found(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();

        /** Public removed Web / QR / Laundry tracker routes must return 404. */
        $this->get('/s/rusunawa-sejahtera')->assertNotFound();
        $this->get('/qr/demo-token')->assertNotFound();
        $this->get('/track/rusunawa-sejahtera/INV-RSN-001')->assertNotFound();

        /** Authenticated tenant routes belonging to removed modules must return 404. */
        $removedTenantPaths = [
            '/app/rusunawa-sejahtera/member-subscriptions',
            '/app/rusunawa-sejahtera/membership-plans',
            '/app/rusunawa-sejahtera/laundry-intake',
            '/app/rusunawa-sejahtera/laundry-operations',
            '/app/rusunawa-sejahtera/kitchen-display',
            '/app/rusunawa-sejahtera/pos-tables',
            '/app/rusunawa-sejahtera/website-settings',
            '/app/rusunawa-sejahtera/employees',
            '/app/rusunawa-sejahtera/iot-devices',
            '/app/rusunawa-sejahtera/kpi-evaluations',
        ];

        $this->actingAs($rusunawaOwner);

        foreach ($removedTenantPaths as $path) {
            $this->get($path)->assertNotFound();
        }
    }

    /**
     * Ensure /backoffice panel shows expected Super Admin menus and zero legacy Wallet/Withdraw items.
     */
    public function test_backoffice_sidebar_displays_admin_menus_without_legacy_wallet_items(): void
    {
        /** Arrange seeded Super Admin account. */
        $this->seed(DatabaseSeeder::class);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();

        /** Act by authenticating and loading /backoffice. */
        $this->actingAs($superAdmin)
            ->get('/backoffice')
            ->assertOk();

        $navigation = $this->extractNavigationMap(Filament::getNavigation());

        $this->assertSame(['Paket Langganan', 'Modul Add-On', 'Kode Promo'], array_keys($navigation['Katalog & Promo'] ?? []));
        $this->assertSame(['Riwayat Pengguna', 'Perusahaan & Tenant', 'Pembayaran & Pendapatan'], array_keys($navigation['Pelanggan & Pendapatan'] ?? []));
        $this->assertSame(['Pengaturan Pembayaran Platform', 'Log Webhook Midtrans', 'Audit Log Admin'], array_keys($navigation['Sistem & Monitoring'] ?? []));

        /** Assert no legacy Wallet/Withdraw navigation item exists anywhere in backoffice. */
        $allLabels = array_merge(...array_map('array_keys', array_values($navigation)));
        foreach ($allLabels as $label) {
            $this->assertStringNotContainsStringIgnoringCase('wallet', $label);
            $this->assertStringNotContainsStringIgnoringCase('withdraw', $label);
        }
    }

    /**
     * Ensure ProductResource routes return 200 and optional image_path upload works on Create and Edit pages.
     */
    public function test_product_resource_pages_return_ok_and_support_optional_image_upload(): void
    {
        /** Arrange seeded Toko Maju owner and fake public storage disk. */
        $this->seed(DatabaseSeeder::class);
        Storage::fake('public');

        $owner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $existingProduct = Product::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->firstOrFail();

        /** Assert HTTP 200 on list, create, and edit routes for Toko Maju's ProductResource. */
        $this->actingAs($owner)
            ->get('/app/'.$tokoMaju->slug.'/products')
            ->assertOk()
            ->assertSee($existingProduct->name);

        $this->actingAs($owner)
            ->get('/app/'.$tokoMaju->slug.'/products/create')
            ->assertOk();

        $this->actingAs($owner)
            ->get('/app/'.$tokoMaju->slug.'/products/'.$existingProduct->getKey().'/edit')
            ->assertOk();

        /** Switch Filament Livewire context to Toko Maju and create a product with an optional image. */
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        $uploadedImage = UploadedFile::fake()->image('matcha-latte.png', 300, 300);

        Livewire::test(CreateProduct::class)
            ->fillForm([
                'name' => 'Matcha Latte',
                'slug' => 'matcha-latte',
                'type' => ProductType::Goods->value,
                'track_stock' => true,
                'show_on_web' => false,
                'image_path' => $uploadedImage,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = Product::query()
            ->where('company_id', $tokoMaju->getKey())
            ->where('slug', 'matcha-latte')
            ->firstOrFail();

        $this->assertNotNull($created->image_path);
        Storage::disk('public')->assertExists((string) $created->image_path);

        /** Create a second product without an image and verify initials fallback works cleanly. */
        Livewire::test(CreateProduct::class)
            ->fillForm([
                'name' => 'Teh Melati',
                'slug' => 'teh-melati',
                'type' => ProductType::Goods->value,
                'track_stock' => true,
                'show_on_web' => false,
                'image_path' => null,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $noImageProduct = Product::query()
            ->where('company_id', $tokoMaju->getKey())
            ->where('slug', 'teh-melati')
            ->firstOrFail();

        $this->assertNull($noImageProduct->image_path);
        $this->assertNull($noImageProduct->getImageUrl());
        $this->assertSame('TM', $noImageProduct->getInitials());

        /** Update the no-image product via EditProduct to attach an image and verify ListProducts displays both. */
        $replacementImage = UploadedFile::fake()->image('teh-melati.jpg', 250, 250);

        Livewire::test(EditProduct::class, ['record' => $noImageProduct->getKey()])
            ->fillForm([
                'image_path' => $replacementImage,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $noImageProduct->refresh();
        $this->assertNotNull($noImageProduct->image_path);
        Storage::disk('public')->assertExists((string) $noImageProduct->image_path);

        Livewire::test(ListProducts::class)
            ->assertCanSeeTableRecords([$existingProduct, $created, $noImageProduct]);
    }

    /**
     * Flatten Filament navigation groups into [groupLabel => [itemLabel => itemUrl]].
     *
     * @param  array<int, NavigationGroup>  $groups
     * @return array<string, array<string, string>>
     */
    private function extractNavigationMap(array $groups): array
    {
        $map = [];

        foreach ($groups as $group) {
            $groupLabel = $group->getLabel() ?? '__ungrouped__';
            $items = [];

            foreach ($group->getItems() as $item) {
                if (! $item instanceof NavigationItem) {
                    continue;
                }

                $items[$item->getLabel()] = (string) $item->getUrl();
            }

            if ($items !== []) {
                $map[$groupLabel] = $items;
            }
        }

        return $map;
    }
}
