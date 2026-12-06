<?php

declare(strict_types=1);

namespace Modules\Core\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\Journal;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Enums\StockAdjustmentReason;
use Modules\Core\Filament\Resources\StockAdjustmentResource;
use Modules\Core\Models\Branch;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\StockAdjustment;
use Modules\Core\Models\Tag;
use Modules\Core\Services\StockAdjustmentService;
use Modules\Core\Services\StockMovementService;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Enums\CompanyRole;
use Modules\Platform\Models\SaasModule;
use Tests\TestCase;

/**
 * Verifies Stock Opname / Adjustment bcmath precision, conditional Accounting journaling, Tag propagation, module gating, and RBAC.
 */
class StockAdjustmentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Filament tenant context after each test.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);

        parent::tearDown();
    }

    /**
     * Ensure negative and positive adjustments update inv_stocks precisely and post balanced journals with Tags when accounting is active.
     */
    public function test_negative_and_positive_stock_adjustments_update_stock_and_post_balanced_tagged_journals(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'WRG-GALON-19L')->firstOrFail();
        $warungTag = Tag::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('slug', 'warung')->firstOrFail();

        $stockBefore = InventoryStock::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('product_variant_id', $variant->getKey())
            ->firstOrFail();

        $initialQty = bcadd((string) $stockBefore->quantity, '0', 2);
        $service = app(StockAdjustmentService::class);

        /** 1. Negative adjustment (-2 units damaged) -> Dr 6103 Expense / Cr 1201 Inventory with Warung tag. */
        $countedDown = bcsub($initialQty, '2.00', 2);
        $negAdjustment = $service->createAdjustment($rusunawa, $owner, [
            'branch_id' => $branch->getKey(),
            'adjustment_date' => now()->toDateString(),
            'reason' => StockAdjustmentReason::Damaged->value,
            'notes' => '2 galon bocor saat opname',
            'tag_ids' => [$warungTag->getKey()],
            'items' => [
                [
                    'product_variant_id' => $variant->getKey(),
                    'counted_quantity' => $countedDown,
                ],
            ],
        ]);

        $stockBefore->refresh();
        $this->assertSame($countedDown, bcadd((string) $stockBefore->quantity, '0', 2));

        $expectedNegImpact = bcmul('-2.0000', (string) $variant->cost_price, 4);
        $this->assertSame($expectedNegImpact, (string) $negAdjustment->total_value_impact);
        $this->assertNotNull($negAdjustment->journal_entry_id);

        $negJournal = Journal::query()->withoutGlobalScope('company')->with(['items.account', 'tags'])->findOrFail($negAdjustment->journal_entry_id);
        $this->assertContains($warungTag->getKey(), $negJournal->tags->pluck('id')->all());

        $debit6103 = $negJournal->items->firstWhere('account.code', '6103');
        $credit1201 = $negJournal->items->firstWhere('account.code', '1201');
        $this->assertNotNull($debit6103);
        $this->assertNotNull($credit1201);
        $this->assertSame(substr($expectedNegImpact, 1), (string) $debit6103->debit);
        $this->assertSame(substr($expectedNegImpact, 1), (string) $credit1201->credit);

        /** 2. Positive adjustment (+3 units found) -> Dr 1201 Inventory / Cr 4201 Surplus Income with Warung tag. */
        $countedUp = bcadd($countedDown, '3.00', 2);
        $posAdjustment = $service->createAdjustment($rusunawa, $owner, [
            'branch_id' => $branch->getKey(),
            'adjustment_date' => now()->toDateString(),
            'reason' => StockAdjustmentReason::Found->value,
            'notes' => '3 galon ditemukan di gudang belakang',
            'tag_ids' => [$warungTag->getKey()],
            'items' => [
                [
                    'product_variant_id' => $variant->getKey(),
                    'counted_quantity' => $countedUp,
                ],
            ],
        ]);

        $stockBefore->refresh();
        $this->assertSame($countedUp, bcadd((string) $stockBefore->quantity, '0', 2));

        $expectedPosImpact = bcmul('3.0000', (string) $variant->cost_price, 4);
        $this->assertSame($expectedPosImpact, (string) $posAdjustment->total_value_impact);
        $this->assertNotNull($posAdjustment->journal_entry_id);

        $posJournal = Journal::query()->withoutGlobalScope('company')->with(['items.account', 'tags'])->findOrFail($posAdjustment->journal_entry_id);
        $debit1201 = $posJournal->items->firstWhere('account.code', '1201');
        $credit4201 = $posJournal->items->firstWhere('account.code', '4201');
        $this->assertNotNull($debit1201);
        $this->assertNotNull($credit4201);
        $this->assertSame($expectedPosImpact, (string) $debit1201->debit);
        $this->assertSame($expectedPosImpact, (string) $credit4201->credit);

        /** 3. Zero-delta adjustment must be rejected. */
        $this->expectException(DomainException::class);
        $service->createAdjustment($rusunawa, $owner, [
            'branch_id' => $branch->getKey(),
            'adjustment_date' => now()->toDateString(),
            'reason' => StockAdjustmentReason::Opname->value,
            'items' => [
                [
                    'product_variant_id' => $variant->getKey(),
                    'counted_quantity' => $countedUp,
                ],
            ],
        ]);
    }

    /**
     * Ensure stock adjustments succeed cleanly without creating Accounting journals when accounting module is inactive.
     */
    public function test_stock_adjustment_works_gracefully_without_accounting_module(): void
    {
        $this->seed(DatabaseSeeder::class);

        $company = Company::factory()->create(['slug' => 'inv-only-opname-co']);
        $owner = User::factory()->create(['is_super_admin' => false]);
        $company->users()->attach($owner->getKey(), ['is_owner' => true, 'role' => CompanyRole::Owner->value]);

        $inventoryModuleId = (int) SaasModule::query()->where('slug', 'inventory')->value('id');
        app(ActivateCompanyModulesAction::class)->execute($company, [$inventoryModuleId]);

        $branch = Branch::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => 'MAIN',
            'name' => 'Gudang Utama',
            'is_main' => true,
        ]);

        $product = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'name' => 'Kertas A4',
            'slug' => 'kertas-a4',
            'type' => ProductType::Goods,
            'track_stock' => true,
            'show_on_web' => false,
        ]);

        $variant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_id' => $product->getKey(),
            'name' => 'Rim 70gsm',
            'sku' => 'KRT-A4-70',
            'unit' => ProductUnit::Pcs,
            'cost_price' => '45000.0000',
            'selling_price' => '55000.0000',
            'is_active' => true,
        ]);

        app(StockMovementService::class)->recordStockIn($company, $branch, $variant, '10.00', '45000.0000');

        $adjustment = app(StockAdjustmentService::class)->createAdjustment($company, $owner, [
            'branch_id' => $branch->getKey(),
            'adjustment_date' => now()->toDateString(),
            'reason' => StockAdjustmentReason::Lost->value,
            'items' => [
                ['product_variant_id' => $variant->getKey(), 'counted_quantity' => '8.00'],
            ],
        ]);

        $this->assertNull($adjustment->journal_entry_id);
        $this->assertSame('-90000.0000', (string) $adjustment->total_value_impact);
        $this->assertSame(0, Journal::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->count());

        $updatedQty = InventoryStock::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('product_variant_id', $variant->getKey())
            ->value('quantity');
        $this->assertSame('8.00', bcadd((string) $updatedQty, '0', 2));
    }

    /**
     * Ensure StockAdjustmentResource allows Owner & WarehouseStaff (200) and blocks Cashier, FinanceAdmin, and non-inventory tenants (403).
     */
    public function test_stock_adjustment_resource_enforces_rbac_and_inventory_module_guard(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $warehouse = User::query()->where('email', 'gudang.rusunawa@test.com')->firstOrFail();
        $finance = User::query()->where('email', 'keuangan.rusunawa@test.com')->firstOrFail();
        $cashier = User::query()->where('email', 'kasir.rusunawa@test.com')->firstOrFail();

        $indexUrl = StockAdjustmentResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app');

        /** Seeded ADJ-RSN-001 should exist and be visible to Owner and WarehouseStaff. */
        $this->assertTrue(StockAdjustment::query()->withoutGlobalScope('company')->where('adjustment_number', 'ADJ-RSN-001')->exists());

        $this->actingAs($owner)->get($indexUrl)->assertOk()->assertSee('ADJ-RSN-001');

        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);
        $this->actingAs($warehouse)->get($indexUrl)->assertOk()->assertSee('ADJ-RSN-001');

        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);
        $this->actingAs($finance)->get($indexUrl)->assertForbidden();

        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);
        $this->actingAs($cashier)->get($indexUrl)->assertForbidden();

        /** Tenant without inventory module receives 403 Forbidden even for its Owner. */
        $noInvCompany = Company::factory()->create(['slug' => 'no-inv-opname-co']);
        $noInvOwner = User::factory()->create(['is_super_admin' => false]);
        $noInvCompany->users()->attach($noInvOwner->getKey(), ['is_owner' => true, 'role' => CompanyRole::Owner->value]);

        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);
        $this->actingAs($noInvOwner)
            ->get(StockAdjustmentResource::getUrl('index', ['tenant' => $noInvCompany], panel: 'app'))
            ->assertForbidden();
    }
}

