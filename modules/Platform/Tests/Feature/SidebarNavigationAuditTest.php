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
 * Anti-regression audit verifying Filament sidebar navigation across all 9 modules and panels.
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
     * Ensure Toko Maju (pos + accounting) sees Core, POS, Accounting, Billing, Settings and no inactive modules.
     */
    public function test_toko_maju_sidebar_displays_core_pos_accounting_and_hides_inactive_modules(): void
    {
        /** Arrange seeded demo data and Toko Maju owner. */
        $this->seed(DatabaseSeeder::class);

        $owner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        /** Act by authenticating and requesting the tenant panel root to resolve live Filament navigation. */
        $this->actingAs($owner)
            ->get('/app/'.$tokoMaju->slug)
            ->assertOk();

        $navigation = $this->extractNavigationMap(Filament::getNavigation());

        /** Assert all Core groups and items are present. */
        $this->assertSame(['Branches', 'Categories', 'Products', 'Vouchers'], array_keys($navigation['Master Data'] ?? []));
        $this->assertSame(['Contacts'], array_keys($navigation['CRM'] ?? []));
        $this->assertSame(['Inventory Stocks'], array_keys($navigation['Inventori'] ?? []));

        /** Assert Transaction + POS items are present with Kasir POS pointing to /pos/toko-maju and adaptive Riwayat Penjualan label. */
        $this->assertSame(
            ['Kasir POS', 'Riwayat Penjualan', 'Verifikasi Pembayaran', 'Shift Kasir'],
            array_keys($navigation['Transaksi & POS'] ?? []),
        );
        $this->assertStringEndsWith('/pos/toko-maju', $navigation['Transaksi & POS']['Kasir POS']);
        $this->assertStringEndsWith('/app/toko-maju/orders', $navigation['Transaksi & POS']['Riwayat Penjualan']);

        /** Assert Accounting, Billing, and Settings groups are present. */
        $this->assertSame(
            ['Financial Reports', 'Chart of Accounts', 'Expenses', 'Journals'],
            array_keys($navigation['Akuntansi'] ?? []),
        );
        $this->assertSame(['Active Modules'], array_keys($navigation['Billing'] ?? []));
        $this->assertSame(
            ['Company Settings', 'Rekening & QRIS Manual', 'Log Notifikasi WhatsApp'],
            array_keys($navigation['Settings'] ?? []),
        );

        /** Assert inactive modules and their groups do not appear in Toko Maju's sidebar. */
        foreach (['Membership', 'HRIS & Payroll', 'IoT Absensi', 'KPI Karyawan', 'Operasional Laundry', 'Web & Katalog'] as $forbiddenGroup) {
            $this->assertArrayNotHasKey($forbiddenGroup, $navigation);
        }

        $this->assertArrayNotHasKey('Meja & QR Order', $navigation['Transaksi & POS']);
        $this->assertArrayNotHasKey('Layar Dapur (KDS)', $navigation['Transaksi & POS']);
    }

    /**
     * Ensure Gym Sehat (membership + accounting + web) sees Core, Membership, Accounting, Web and hides POS/QR/HRIS/IoT/KPI/Laundry.
     */
    public function test_gym_sehat_sidebar_displays_membership_accounting_web_and_hides_pos_and_other_modules(): void
    {
        /** Arrange seeded demo data and Gym Sehat owner. */
        $this->seed(DatabaseSeeder::class);

        $owner2 = User::query()->where('email', 'owner2@test.com')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();

        /** Act by authenticating and loading Gym Sehat's /app panel. */
        $this->actingAs($owner2)
            ->get('/app/'.$gymSehat->slug)
            ->assertOk();

        $navigation = $this->extractNavigationMap(Filament::getNavigation());

        /** Assert Core, Membership, Accounting, Web & Katalog, Billing, Settings, and Transaksi & Tagihan items are shown. */
        $this->assertSame(['Branches', 'Categories', 'Products', 'Vouchers'], array_keys($navigation['Master Data'] ?? []));
        $this->assertSame(['Contacts'], array_keys($navigation['CRM'] ?? []));
        $this->assertSame(['Inventory Stocks'], array_keys($navigation['Inventori'] ?? []));
        $this->assertSame(['Tagihan & Transaksi', 'Verifikasi Pembayaran'], array_keys($navigation['Transaksi & Tagihan'] ?? []));
        $this->assertStringEndsWith('/app/gym-sehat/orders', $navigation['Transaksi & Tagihan']['Tagihan & Transaksi']);
        $this->assertStringEndsWith('/app/gym-sehat/payment-verifications', $navigation['Transaksi & Tagihan']['Verifikasi Pembayaran']);
        $this->assertSame(
            ['Financial Reports', 'Chart of Accounts', 'Expenses', 'Journals'],
            array_keys($navigation['Akuntansi'] ?? []),
        );
        $this->assertSame(
            ['Meja Check-In Member', 'Paket Membership', 'Langganan Member', 'Riwayat Check-In'],
            array_keys($navigation['Membership'] ?? []),
        );
        $this->assertSame(['Pengaturan Website', 'Banner Storefront'], array_keys($navigation['Web & Katalog'] ?? []));
        $this->assertSame(['Active Modules'], array_keys($navigation['Billing'] ?? []));
        $this->assertSame(
            ['Company Settings', 'Rekening & QRIS Manual', 'Log Notifikasi WhatsApp'],
            array_keys($navigation['Settings'] ?? []),
        );

        /** Assert POS, QR Order, KDS, HRIS, IoT, KPI, and Laundry groups are completely hidden. */
        foreach (['Transaksi & POS', 'HRIS & Payroll', 'IoT Absensi', 'KPI Karyawan', 'Operasional Laundry'] as $forbiddenGroup) {
            $this->assertArrayNotHasKey($forbiddenGroup, $navigation);
        }
    }

    /**
     * Ensure all non-POS demo tenants see Transaksi & Tagihan, access orders & payment verification (200), and stay blocked from POS/QR/KDS (403).
     */
    public function test_non_pos_tenants_see_transaksi_dan_tagihan_group_and_stay_blocked_from_pos_routes(): void
    {
        /** Arrange seeded demo data across all 5 non-POS demo tenants. */
        $this->seed(DatabaseSeeder::class);

        $nonPosTenants = [
            ['email' => 'kost@test.com', 'slug' => 'kost-harmoni'],
            ['email' => 'owner2@test.com', 'slug' => 'gym-sehat'],
            ['email' => 'bimbel@test.com', 'slug' => 'bimbel-cerdas'],
            ['email' => 'jasa@test.com', 'slug' => 'prima-service'],
            ['email' => 'office@test.com', 'slug' => 'sinergi-karya'],
        ];

        foreach ($nonPosTenants as $tenantInfo) {
            $user = User::query()->where('email', $tenantInfo['email'])->firstOrFail();
            $company = Company::query()->where('slug', $tenantInfo['slug'])->firstOrFail();

            $this->actingAs($user)
                ->get('/app/'.$company->slug)
                ->assertOk();

            $navigation = $this->extractNavigationMap(Filament::getNavigation());

            $this->assertArrayHasKey('Transaksi & Tagihan', $navigation, "Missing Transaksi & Tagihan for {$company->slug}");
            $this->assertSame(
                ['Tagihan & Transaksi', 'Verifikasi Pembayaran'],
                array_keys($navigation['Transaksi & Tagihan']),
                "Unexpected items in Transaksi & Tagihan for {$company->slug}",
            );
            $this->assertArrayNotHasKey('Transaksi & POS', $navigation, "Unexpected Transaksi & POS group for {$company->slug}");

            $allLabels = array_merge(...array_map('array_keys', array_values($navigation)));
            foreach (['Kasir POS', 'Shift Kasir', 'Meja & QR Order', 'Layar Dapur (KDS)'] as $forbiddenItem) {
                $this->assertNotContains($forbiddenItem, $allLabels, "Forbidden item {$forbiddenItem} visible for {$company->slug}");
            }

            /** Assert core transaction routes return HTTP 200 while POS and QR routes return HTTP 403. */
            $this->get('/app/'.$company->slug.'/orders')->assertOk();
            $this->get('/app/'.$company->slug.'/orders/create')->assertOk();
            $this->get('/app/'.$company->slug.'/payment-verifications')->assertOk();
            $this->get('/pos/'.$company->slug)->assertForbidden();
            $this->get('/app/'.$company->slug.'/pos-shifts')->assertForbidden();
            $this->get('/app/'.$company->slug.'/pos-tables')->assertForbidden();

            $this->flushSession();
            Filament::setTenant(null, isQuiet: true);
        }

        /** Assert Kost Harmoni can create a new invoice order through CreateOrder without pos_shift_id. */
        $kostOwner = User::query()->where('email', 'kost@test.com')->firstOrFail();
        $kostHarmoni = Company::query()->where('slug', 'kost-harmoni')->firstOrFail();

        $this->actingAs($kostOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($kostHarmoni, isQuiet: true);

        $kostBranch = Branch::query()->withoutGlobalScopes()->where('company_id', $kostHarmoni->getKey())->firstOrFail();
        $kostContact = Contact::query()->withoutGlobalScopes()->where('company_id', $kostHarmoni->getKey())->where('code', 'KST-001')->firstOrFail();
        $kostVariant = ProductVariant::query()->withoutGlobalScopes()->where('company_id', $kostHarmoni->getKey())->where('sku', 'KST-KAMAR-AC')->firstOrFail();

        Livewire::test(CreateOrder::class)
            ->fillForm([
                'branch_id' => $kostBranch->getKey(),
                'contact_id' => $kostContact->getKey(),
                'channel' => OrderChannel::Invoice->value,
                'notes' => 'Tagihan audit sidebar Kost Harmoni',
                'items' => [
                    [
                        'product_variant_id' => $kostVariant->getKey(),
                        'qty' => '1.00',
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertTrue(
            Order::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $kostHarmoni->getKey())
                ->where('notes', 'Tagihan audit sidebar Kost Harmoni')
                ->exists(),
        );
    }

    /**
     * Ensure Nusantara Group (all 9 modules active) displays every single Resource and Custom Page without omissions.
     */
    public function test_nusantara_group_sidebar_displays_all_nine_modules_completely(): void
    {
        /** Arrange seeded demo data and Enterprise owner with all 9 active modules. */
        $this->seed(DatabaseSeeder::class);

        $enterprise = User::query()->where('email', 'enterprise@test.com')->firstOrFail();
        $nusantara = Company::query()->where('slug', 'nusantara-group')->firstOrFail();

        /** Act by authenticating and loading Nusantara Group's /app panel. */
        $this->actingAs($enterprise)
            ->get('/app/'.$nusantara->slug)
            ->assertOk();

        $navigation = $this->extractNavigationMap(Filament::getNavigation());

        $expectedGroups = [
            'Master Data' => ['Branches', 'Categories', 'Products', 'Vouchers'],
            'CRM' => ['Contacts'],
            'Inventori' => ['Inventory Stocks'],
            'Transaksi & POS' => [
                'Kasir POS',
                'Pesanan & Transaksi',
                'Verifikasi Pembayaran',
                'Shift Kasir',
                'Layar Dapur (KDS)',
                'Meja & QR Order',
            ],
            'Akuntansi' => ['Financial Reports', 'Chart of Accounts', 'Expenses', 'Journals'],
            'Membership' => ['Meja Check-In Member', 'Paket Membership', 'Langganan Member', 'Riwayat Check-In'],
            'Operasional Laundry' => ['Terima Cucian', 'Papan Operasional Laundry', 'Tahapan Kerja Laundry'],
            'Web & Katalog' => ['Pengaturan Website', 'Banner Storefront'],
            'HRIS & Payroll' => ['Departemen', 'Jabatan', 'Shift Kerja', 'Karyawan', 'Absensi', 'Cuti & Izin', 'Payroll & Slip Gaji'],
            'IoT Absensi' => ['Perangkat ESP32', 'Log Tap IoT', 'Monitor & Panduan IoT'],
            'KPI Karyawan' => ['Scorecard KPI', 'Indikator KPI', 'Skema Bonus & Grade', 'Periode Penilaian', 'Evaluasi Karyawan'],
            'Billing' => ['Active Modules'],
            'Settings' => ['Company Settings', 'Rekening & QRIS Manual', 'Log Notifikasi WhatsApp'],
        ];

        foreach ($expectedGroups as $group => $expectedLabels) {
            $this->assertArrayHasKey($group, $navigation, "Missing navigation group: {$group}");
            $this->assertSame($expectedLabels, array_keys($navigation[$group]), "Mismatch in group: {$group}");
        }
    }

    /**
     * Ensure Kilat Laundry displays Terima Cucian first inside Operasional Laundry and routes cleanly.
     */
    public function test_kilat_laundry_sidebar_displays_terima_cucian_at_top_of_operasional_laundry(): void
    {
        $this->seed(DatabaseSeeder::class);

        $laundryOwner = User::query()->where('email', 'laundry@test.com')->firstOrFail();
        $kilatLaundry = Company::query()->where('slug', 'kilat-laundry')->firstOrFail();

        $this->actingAs($laundryOwner)
            ->get('/app/'.$kilatLaundry->slug)
            ->assertOk();

        $navigation = $this->extractNavigationMap(Filament::getNavigation());

        $this->assertSame(
            ['Terima Cucian', 'Papan Operasional Laundry', 'Tahapan Kerja Laundry'],
            array_keys($navigation['Operasional Laundry'] ?? []),
        );
        $this->get($navigation['Operasional Laundry']['Terima Cucian'])->assertOk();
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

        $this->assertSame(['Companies'], array_keys($navigation['Tenant Management'] ?? []));
        $this->assertSame(['Saas Bundles', 'Saas Modules'], array_keys($navigation['SaaS Catalog'] ?? []));
        $this->assertSame(['Midtrans Platform (SaaS)'], array_keys($navigation['Pengaturan Platform'] ?? []));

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

