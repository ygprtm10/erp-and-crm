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
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $cvMandiri = Company::query()->where('slug', 'cv-mandiri-jasa')->firstOrFail();

        /** Assert exact record counts across all 3 companies without duplication across consecutive seed runs. */
        $this->assertSame(3, Branch::query()->withoutGlobalScope('company')->count());
        $this->assertSame(10, Contact::query()->withoutGlobalScope('company')->count());
        $this->assertSame(6, Category::query()->withoutGlobalScope('company')->count());
        $this->assertSame(14, Product::query()->withoutGlobalScope('company')->count());
        $this->assertSame(14, ProductVariant::query()->withoutGlobalScope('company')->count());
        $this->assertSame(7, InventoryStock::query()->withoutGlobalScope('company')->count());
        $this->assertSame(7, StockMovement::query()->withoutGlobalScope('company')->count());
        $this->assertSame(3, Voucher::query()->withoutGlobalScope('company')->count());

        /** Assert BelongsToCompany strictly scopes queries when switching active Filament tenant. */
        Filament::setTenant($tokoMaju, isQuiet: true);
        $this->assertEqualsCanonicalizing(
            ['Kopi Arabika 250g', 'Beras Pandan Wangi 5kg', 'Minyak Goreng 2L'],
            Product::query()->pluck('name')->all(),
        );
        $this->assertSame(['HEMAT10'], Voucher::query()->pluck('code')->all());
        $this->assertCount(3, InventoryStock::query()->get());

        Filament::setTenant($rusunawa, isQuiet: true);
        $this->assertCount(5, Contact::query()->get());
        $this->assertSame(3, Contact::query()->where('is_customer', true)->count());
        $this->assertSame(2, Contact::query()->where('is_vendor', true)->count());
        $this->assertCount(8, Product::query()->get());
        $this->assertSame(['WARGA10'], Voucher::query()->pluck('code')->all());
        $this->assertCount(3, InventoryStock::query()->get());

        Filament::setTenant($cvMandiri, isQuiet: true);
        $this->assertSame(['JASA50K'], Voucher::query()->pluck('code')->all());
        $this->assertSame(['15.00'], InventoryStock::query()->pluck('quantity')->all());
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
