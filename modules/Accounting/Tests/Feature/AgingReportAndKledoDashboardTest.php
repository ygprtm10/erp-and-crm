<?php

declare(strict_types=1);

namespace Modules\Accounting\Tests\Feature;

use App\Filament\App\Widgets\KledoCashflowChartWidget;
use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Services\FinancialReportService;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\Tag;
use Modules\Platform\Models\CompanySetting;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\PurchaseBillService;
use Tests\TestCase;

/**
 * Verifies 5-bucket AR/AP Aging reports (with optional Tag filtering & bcmath precision) and Kledo Dashboard widgets across Elite, Pro, and Starter tenants.
 */
class AgingReportAndKledoDashboardTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Filament tenant context after each test case.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);

        parent::tearDown();
    }

    /**
     * Verify AR Aging and AP Aging distribute open receivables/payables across all 5 buckets accurately using bcmath and filter cleanly by Tag.
     */
    public function test_receivables_and_payables_aging_reports_compute_all_five_buckets_accurately(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $customer = Contact::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', 'PENGHUNI-101')->firstOrFail();
        $supplier = Contact::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', 'VEND-001')->firstOrFail();
        $serviceVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'LND-BEDCOVER')->firstOrFail();
        $sewaTag = Tag::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('slug', 'sewa-kamar')->firstOrFail();
        $laundryTag = Tag::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('slug', 'laundry')->firstOrFail();

        $asOf = now()->startOfDay();
        $orderService = app(OrderCreationService::class);
        $billService = app(PurchaseBillService::class);
        $reportService = app(FinancialReportService::class);

        /** Create 5 unpaid Sales Invoices (1 per aging bucket) tagged exclusively with Laundry (each qty=1 => Rp 25,000). */
        $arOffsets = [
            'current' => 5,      // due in 5 days
            'days_1_30' => -10,  // 10 days overdue
            'days_31_60' => -45, // 45 days overdue
            'days_61_90' => -75, // 75 days overdue
            'days_over_90' => -120, // 120 days overdue
        ];

        foreach ($arOffsets as $label => $dayOffset) {
            $orderService->createOrder(
                company: $rusunawa,
                branch: $branch,
                channel: OrderChannel::Invoice,
                items: [['product_variant_id' => (int) $serviceVariant->getKey(), 'qty' => '1.00']],
                contact: $customer,
                createdBy: $owner,
                dueDate: $asOf->copy()->addDays($dayOffset),
                orderNumber: 'INV-AGE-'.strtoupper($label),
                initialStatus: OrderStatus::Pending,
                tagIds: [(int) $laundryTag->getKey()],
            );
        }

        /** Filter AR Aging by Laundry tag: seeded INV-RSN-002 (53,000 current) + 5 new invoices (25,000 each). */
        $arLaundry = $reportService->getReceivablesAging($rusunawa, $asOf, (int) $laundryTag->getKey());
        $this->assertSame('78000.0000', $arLaundry['totals']['current']); // 53000 + 25000
        $this->assertSame('25000.0000', $arLaundry['totals']['days_1_30']);
        $this->assertSame('25000.0000', $arLaundry['totals']['days_31_60']);
        $this->assertSame('25000.0000', $arLaundry['totals']['days_61_90']);
        $this->assertSame('25000.0000', $arLaundry['totals']['days_over_90']);
        $this->assertSame('178000.0000', $arLaundry['totals']['total']);

        /** Create 5 unpaid Purchase Bills (1 per aging bucket) tagged exclusively with Sewa Kamar (Rp 100,000 each). */
        $apOffsets = [
            'current' => 4,
            'days_1_30' => -15,
            'days_31_60' => -40,
            'days_61_90' => -80,
            'days_over_90' => -105,
        ];

        foreach ($apOffsets as $label => $dayOffset) {
            $billService->createBill($rusunawa, $owner, [
                'branch_id' => (int) $branch->getKey(),
                'contact_id' => (int) $supplier->getKey(),
                'bill_number' => 'BILL-AGE-'.strtoupper($label),
                'bill_date' => $asOf->copy()->subDays(130)->toDateString(),
                'due_date' => $asOf->copy()->addDays($dayOffset)->toDateString(),
                'tags' => [(int) $sewaTag->getKey()],
                'items' => [
                    ['item_name' => 'Pemeliharaan '.$label, 'quantity' => '1.00', 'unit_cost' => '100000.0000'],
                ],
            ]);
        }

        $apSewa = $reportService->getPayablesAging($rusunawa, $asOf, (int) $sewaTag->getKey());
        $this->assertSame('100000.0000', $apSewa['totals']['current']);
        $this->assertSame('100000.0000', $apSewa['totals']['days_1_30']);
        $this->assertSame('100000.0000', $apSewa['totals']['days_31_60']);
        $this->assertSame('100000.0000', $apSewa['totals']['days_61_90']);
        $this->assertSame('100000.0000', $apSewa['totals']['days_over_90']);
        $this->assertSame('500000.0000', $apSewa['totals']['total']);
    }

    /**
     * Verify Kledo Dashboard renders HTTP 200 across Elite, Pro, and Starter (0 add-on modules) tenants with proper module-gated widget visibility.
     */
    public function test_kledo_dashboard_renders_cleanly_across_elite_pro_and_starter_tenants(): void
    {
        $this->seed(DatabaseSeeder::class);

        /** 1. Elite tenant (Rusunawa Sejahtera) sees all 4 KPI cards, Cashflow chart, and Upcoming/Overdue bills. */
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();

        $this->actingAs($rusunawaOwner)
            ->get('/app/'.$rusunawa->slug)
            ->assertOk()
            ->assertSee('Total Saldo Kas & Bank')
            ->assertSee('Piutang Belum Dibayar')
            ->assertSee('Utang Belum Dibayar')
            ->assertSee('Laba Bersih Bulan Ini')
            ->assertSee('Arus Kas 6 Bulan Terakhir')
            ->assertSee('Tagihan Segera Jatuh Tempo & Overdue')
            ->assertSee('BILL-RSN-002');

        $this->assertTrue(KledoCashflowChartWidget::canView());

        /** 2. Pro tenant (CV Mandiri Jasa) renders dashboard cleanly with accounting widgets. */
        $cvMandiri = Company::query()->where('slug', 'cv-mandiri-jasa')->firstOrFail();
        $jasaOwner = User::query()->where('email', 'jasa@test.com')->firstOrFail();

        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);

        $this->actingAs($jasaOwner)
            ->get('/app/'.$cvMandiri->slug)
            ->assertOk()
            ->assertSee('Total Saldo Kas & Bank')
            ->assertSee('BILL-JASA-001');

        /** 3. Starter tenant (ZERO add-on modules) renders dashboard cleanly without Cash & Bank or Cashflow chart widgets. */
        $starterUser = User::factory()->create(['email' => 'starter-dash@test.com']);
        $starterCompany = Company::query()->create([
            'name' => 'UMKM Starter Dashboard',
            'slug' => 'umkm-starter-dashboard',
            'active_modules' => [],
        ]);
        $starterCompany->users()->attach($starterUser->getKey());
        CompanySetting::query()->withoutGlobalScope('company')->create(['company_id' => $starterCompany->getKey()]);

        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);

        $this->actingAs($starterUser)
            ->get('/app/'.$starterCompany->slug)
            ->assertOk()
            ->assertSee('Piutang Belum Dibayar')
            ->assertSee('Utang Belum Dibayar')
            ->assertSee('Tagihan Segera Jatuh Tempo & Overdue')
            ->assertDontSee('Total Saldo Kas & Bank')
            ->assertDontSee('Arus Kas 6 Bulan Terakhir');

        $this->assertFalse(KledoCashflowChartWidget::canView());
    }
}

