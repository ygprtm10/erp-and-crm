<?php

declare(strict_types=1);

namespace Modules\Core\Tests\Unit;

use App\Models\Company;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Database\Seeders\CoreDemoSeeder;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Category;
use Modules\Core\Models\Contact;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\StockMovement;
use Modules\Core\Models\Voucher;
use Modules\Platform\Database\Seeders\SaasBundleSeeder;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Database\Seeders\SuperAdminSeeder;
use Modules\Platform\Database\Seeders\TenantDemoSeeder;
use Modules\Platform\Events\CompanyRegistered;
use Tests\TestCase;

/**
 * Unit tests verifying Core model tenant isolation, CompanyRegistered branch provisioning, and CoreDemoSeeder idempotency.
 */
class CoreTenancyAndSeederTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Clear any active Filament tenant after each test.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null);

        parent::tearDown();
    }

    /**
     * Ensure CoreDemoSeeder populates distinct isolated data for all 10 demo companies idempotently.
     */
    public function test_core_demo_seeder_is_idempotent_and_isolates_tenant_datasets(): void
    {
        /** Act by running Platform and Core seeders twice consecutively. */
        $seeders = [
            SuperAdminSeeder::class,
            SaasModuleSeeder::class,
            SaasBundleSeeder::class,
            TenantDemoSeeder::class,
            CoreDemoSeeder::class,
        ];
        $this->seed($seeders);
        $this->seed($seeders);

        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();
        $kopiNusantara = Company::query()->where('slug', 'kopi-nusantara')->firstOrFail();

        /** Assert exact record counts across all 10 companies without duplication across consecutive seed runs. */
        $this->assertSame(10, Branch::query()->withoutGlobalScope('company')->count());
        $this->assertSame(40, Contact::query()->withoutGlobalScope('company')->count());
        $this->assertSame(15, Category::query()->withoutGlobalScope('company')->count());
        $this->assertSame(26, Product::query()->withoutGlobalScope('company')->count());
        $this->assertSame(26, ProductVariant::query()->withoutGlobalScope('company')->count());
        $this->assertSame(5, InventoryStock::query()->withoutGlobalScope('company')->count());
        $this->assertSame(5, StockMovement::query()->withoutGlobalScope('company')->count());
        $this->assertSame(5, Voucher::query()->withoutGlobalScope('company')->count());

        /** Assert BelongsToCompany strictly scopes queries when switching active Filament tenant. */
        Filament::setTenant($tokoMaju, isQuiet: true);
        $this->assertEqualsCanonicalizing(
            ['Kopi Arabika 250g', 'Beras Pandan Wangi 5kg', 'Minyak Goreng 2L'],
            Product::query()->pluck('name')->all(),
        );
        $this->assertSame(['HEMAT10'], Voucher::query()->pluck('code')->all());
        $this->assertCount(3, InventoryStock::query()->get());

        Filament::setTenant($gymSehat, isQuiet: true);
        $this->assertCount(20, Contact::query()->get());
        $this->assertSame(14, Contact::query()->where('is_member', true)->count());
        $this->assertSame(17, Contact::query()->where('is_customer', true)->count());
        $this->assertSame(3, Contact::query()->where('is_vendor', true)->count());
        $this->assertEqualsCanonicalizing(
            ['Paket Bulanan All-Access', 'Paket Kuota 10 Kunjungan'],
            Product::query()->pluck('name')->all(),
        );
        $this->assertFalse(Product::query()->firstOrFail()->track_stock);
        $this->assertSame([], Voucher::query()->pluck('code')->all());
        $this->assertSame([], InventoryStock::query()->pluck('quantity')->all());

        Filament::setTenant($kopiNusantara, isQuiet: true);
        $this->assertSame(['NGOPI10'], Voucher::query()->pluck('code')->all());
        $this->assertSame(['30.00'], InventoryStock::query()->pluck('quantity')->all());
    }

    /**
     * Ensure CompanyRegistered listener automatically provisions a MAIN branch idempotently.
     */
    public function test_company_registered_listener_provisions_main_branch_idempotently(): void
    {
        /** Arrange a new company. */
        $company = Company::factory()->create(['name' => 'Laundry Bersih']);

        /** Act by dispatching CompanyRegistered twice. */
        CompanyRegistered::dispatch($company);
        CompanyRegistered::dispatch($company);

        /** Assert a single MAIN branch exists for the company. */
        $branches = Branch::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->get();

        $this->assertCount(1, $branches);
        $this->assertSame('MAIN', $branches->first()->code);
        $this->assertTrue($branches->first()->is_main);
    }
}
