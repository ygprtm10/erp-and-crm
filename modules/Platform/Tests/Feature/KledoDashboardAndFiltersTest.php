<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Filament\App\Widgets\KledoCashBankBalancesWidget;
use App\Filament\App\Widgets\KledoCashFlowChartWidget;
use App\Filament\App\Widgets\KledoDivisionBreakdownChartWidget;
use App\Filament\App\Widgets\KledoExecutiveKpiWidget;
use App\Filament\App\Widgets\KledoOperationalAlertsWidget;
use App\Filament\App\Widgets\KledoProfitLossChartWidget;
use App\Filament\App\Widgets\KledoReceivablePayableWidget;
use App\Filament\App\Widgets\KledoWatchlistAccountsWidget;
use App\Filament\App\Widgets\StaffOperationalOverviewWidget;
use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Accounting\Services\KledoDashboardMetricsService;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\Tag;
use Modules\Platform\Filament\Pages\Dashboard;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Services\DashboardPreferenceService;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Services\OrderCreationService;
use Tests\TestCase;

/**
 * End-to-end tests covering the redesigned Kledo Dashboard, interactive Period/Tag/Branch filters, widget customization, PDF export, RBAC, Starter compatibility, and multi-tenant isolation.
 */
class KledoDashboardAndFiltersTest extends TestCase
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
     * Verify Owner sees the full Kledo Dashboard suite including KPI cards, AR/AP cards, charts, Cash & Bank, Watchlist Accounts, Operational Alerts, and header actions.
     */
    public function test_owner_sees_full_kledo_dashboard_components_on_rusunawa_sejahtera(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();

        $this->actingAs($owner)
            ->get('/app/'.$rusunawa->slug)
            ->assertOk()
            ->assertSee('Filter Beranda')
            ->assertSee('Transaksi Baru')
            ->assertSee('Atur Tampilan')
            ->assertSee('Cetak Beranda (PDF)')
            ->assertSee('Total Kas & Bank')
            ->assertSee('Total Penjualan')
            ->assertSee('Total Biaya & Pembelian')
            ->assertSee('Estimasi Laba Bersih')
            ->assertSee('Tagihan yang Perlu Diterima')
            ->assertSee('Tagihan yang Perlu Dibayar')
            ->assertSee('Arus Kas')
            ->assertSee('Laba Rugi')
            ->assertSee('Saldo Kas & Bank')
            ->assertSee('Komposisi Penjualan per Divisi')
            ->assertSee('Akun Pantauan (Watchlist Account)')
            ->assertSee('Tagihan Jatuh Tempo Terdekat');
    }

    /**
     * Verify filtering by Tag / Division (Sewa Kamar vs Warung) isolates sales, costs, and net profit strictly to the selected division using bcmath.
     */
    public function test_tag_division_filter_isolates_sewa_kamar_from_warung_and_laundry(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $sewaTag = Tag::query()->withoutGlobalScopes()->where('company_id', $rusunawa->getKey())->where('slug', 'sewa-kamar')->firstOrFail();
        $warungTag = Tag::query()->withoutGlobalScopes()->where('company_id', $rusunawa->getKey())->where('slug', 'warung')->firstOrFail();

        $metrics = app(KledoDashboardMetricsService::class);

        $allKpi = $metrics->getExecutiveKpiSummary($rusunawa, [
            'period_preset' => KledoDashboardMetricsService::PRESET_THIS_MONTH,
        ]);

        $sewaKpi = $metrics->getExecutiveKpiSummary($rusunawa, [
            'period_preset' => KledoDashboardMetricsService::PRESET_THIS_MONTH,
            'tag_id' => $sewaTag->getKey(),
        ]);

        $warungKpi = $metrics->getExecutiveKpiSummary($rusunawa, [
            'period_preset' => KledoDashboardMetricsService::PRESET_THIS_MONTH,
            'tag_id' => $warungTag->getKey(),
        ]);

        /** Both Sewa Kamar and Warung have positive seeded sales, and each division's sales is strictly less than combined sales. */
        $this->assertTrue(bccomp($sewaKpi['sales']['amount'], '0.0000', 4) > 0);
        $this->assertTrue(bccomp($warungKpi['sales']['amount'], '0.0000', 4) > 0);
        $this->assertTrue(bccomp($sewaKpi['sales']['amount'], $allKpi['sales']['amount'], 4) < 0);
        $this->assertTrue(bccomp($warungKpi['sales']['amount'], $allKpi['sales']['amount'], 4) < 0);

        /** Combined Sewa Kamar + Warung sales must not exceed overall company sales (which also includes Laundry). */
        $sewaPlusWarung = bcadd($sewaKpi['sales']['amount'], $warungKpi['sales']['amount'], 4);
        $this->assertTrue(bccomp($sewaPlusWarung, $allKpi['sales']['amount'], 4) <= 0);

        /** Sewa Kamar net profit equals Sewa Kamar sales minus Sewa Kamar costs with exact 4-decimal bcmath precision. */
        $expectedSewaProfit = bcsub($sewaKpi['sales']['amount'], $sewaKpi['expenses']['amount'], 4);
        $this->assertSame($expectedSewaProfit, $sewaKpi['net_profit']['amount']);

        /** Division breakdown filtered to Sewa Kamar only contains Sewa Kamar and never Warung or Laundry. */
        $sewaDonut = $metrics->getDivisionOrExpenseBreakdown($rusunawa, [
            'period_preset' => KledoDashboardMetricsService::PRESET_THIS_MONTH,
            'tag_id' => $sewaTag->getKey(),
        ]);
        $this->assertSame(['Sewa Kamar'], $sewaDonut['labels']);
    }

    /**
     * Verify Period (last_month & custom) and Branch filters accurately isolate KPI and AR/AP figures via bcmath.
     */
    public function test_period_and_branch_filters_recalculate_kpi_and_receivables_accurately(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $customer = Contact::query()->withoutGlobalScopes()->where('company_id', $rusunawa->getKey())->where('code', 'PENGHUNI-101')->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScopes()->where('company_id', $rusunawa->getKey())->where('sku', 'LND-BEDCOVER')->firstOrFail();

        /** Create a second branch and place a backdated last-month order exclusively inside that branch. */
        $secondBranch = Branch::query()->withoutGlobalScopes()->create([
            'company_id' => $rusunawa->getKey(),
            'code' => 'RSN-BLOK-B',
            'name' => 'Rusunawa Blok B',
            'is_main' => false,
        ]);

        $order = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $secondBranch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => (int) $variant->getKey(), 'qty' => '2.00']],
            contact: $customer,
            createdBy: $owner,
            dueDate: now()->addDays(10),
            orderNumber: 'INV-BLOKB-LASTMONTH',
            initialStatus: OrderStatus::Pending,
        );

        $lastMonthDate = now()->subMonthNoOverflow()->startOfMonth()->addDays(5);
        DB::table('trx_orders')
            ->where('id', $order->getKey())
            ->update([
                'created_at' => $lastMonthDate,
                'updated_at' => $lastMonthDate,
            ]);

        $metrics = app(KledoDashboardMetricsService::class);

        /** Filtering to last_month + Blok B captures strictly the Rp 50,000 backdated order (2 x Rp 25,000). */
        $lastMonthBlokB = $metrics->getExecutiveKpiSummary($rusunawa, [
            'period_preset' => KledoDashboardMetricsService::PRESET_LAST_MONTH,
            'branch_id' => $secondBranch->getKey(),
        ]);
        $this->assertSame('50000.0000', $lastMonthBlokB['sales']['amount']);

        /** Filtering to custom date range excluding that date yields Rp 0 sales on Blok B. */
        $customEmpty = $metrics->getExecutiveKpiSummary($rusunawa, [
            'period_preset' => KledoDashboardMetricsService::PRESET_CUSTOM,
            'start_date' => now()->subMonthsNoOverflow(3)->startOfMonth()->toDateString(),
            'end_date' => now()->subMonthsNoOverflow(3)->endOfMonth()->toDateString(),
            'branch_id' => $secondBranch->getKey(),
        ]);
        $this->assertSame('0.0000', $customEmpty['sales']['amount']);

        /** Filtering AR cards by Blok B isolates only Blok B's Rp 50,000 unpaid receivable. */
        $blokBAr = $metrics->getReceivablePayableCards($rusunawa, [
            'period_preset' => KledoDashboardMetricsService::PRESET_THIS_MONTH,
            'branch_id' => $secondBranch->getKey(),
        ]);
        $this->assertSame('50000.0000', $blokBAr['receivable']['total']);
        $this->assertSame(1, $blokBAr['receivable']['open_count']);
    }

    /**
     * Verify "Atur Tampilan" hides selected widgets strictly for the acting user in the active company without affecting other staff.
     */
    public function test_customize_dashboard_preferences_hides_watchlist_per_user_without_affecting_colleagues(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $financeAdmin = User::query()->where('email', 'keuangan.rusunawa@test.com')->firstOrFail();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);
        $this->actingAs($owner);

        $allKeys = array_keys(app(DashboardPreferenceService::class)->getAvailableWidgetOptions($owner, $rusunawa));
        $withoutWatchlist = array_values(array_diff($allKeys, [DashboardPreferenceService::WIDGET_WATCHLIST_ACCOUNTS]));

        /** Trigger the native Filament modal action "Atur Tampilan" to hide Watchlist Accounts. */
        Livewire::test(Dashboard::class)
            ->callAction('customizeDashboard', data: [
                'visible_widgets' => $withoutWatchlist,
            ])
            ->assertHasNoActionErrors();

        /** Verify preference is persisted on company_user.dashboard_preferences and hides Watchlist for Owner. */
        $this->assertFalse(KledoWatchlistAccountsWidget::canView());
        $this->assertTrue(KledoExecutiveKpiWidget::canView());

        $this->actingAs($owner)
            ->get('/app/'.$rusunawa->slug)
            ->assertOk()
            ->assertDontSee('Akun Pantauan (Watchlist Account)')
            ->assertSee('Total Kas & Bank');

        /** Verify colleague FinanceAdmin in the same company still sees Watchlist Accounts unaffected. */
        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);

        $this->actingAs($financeAdmin)
            ->get('/app/'.$rusunawa->slug)
            ->assertOk()
            ->assertSee('Akun Pantauan (Watchlist Account)');

        $this->assertTrue(KledoWatchlistAccountsWidget::canView());
    }

    /**
     * Verify "Cetak Beranda (PDF)" streams a valid PDF binary matching filters for Owner/FinanceAdmin and blocks unauthorized roles/tenants.
     */
    public function test_print_dashboard_pdf_streams_pdf_for_authorized_users_and_forbids_cashier_warehouse_and_other_tenants(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $financeAdmin = User::query()->where('email', 'keuangan.rusunawa@test.com')->firstOrFail();
        $cashier = User::query()->where('email', 'kasir.rusunawa@test.com')->firstOrFail();
        $warehouse = User::query()->where('email', 'gudang.rusunawa@test.com')->firstOrFail();
        $tokoMajuOwner = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $sewaTag = Tag::query()->withoutGlobalScopes()->where('company_id', $rusunawa->getKey())->where('slug', 'sewa-kamar')->firstOrFail();

        $pdfUrl = route('platform.app.dashboard.export-pdf', [
            'company' => $rusunawa->slug,
            'period_preset' => KledoDashboardMetricsService::PRESET_THIS_MONTH,
            'tag_id' => $sewaTag->getKey(),
        ]);

        /** Owner downloads valid PDF binary starting with %PDF-. */
        $ownerResponse = $this->actingAs($owner)->get($pdfUrl);
        $ownerResponse->assertOk();
        $ownerResponse->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $ownerResponse->streamedContent());

        /** FinanceAdmin is also authorized to download Dashboard PDF. */
        $financeResponse = $this->actingAs($financeAdmin)->get($pdfUrl);
        $financeResponse->assertOk();
        $financeResponse->assertHeader('content-type', 'application/pdf');

        /** Cashier, WarehouseStaff, and cross-tenant Owner MUST receive 403 Forbidden. */
        $this->actingAs($cashier)->get($pdfUrl)->assertForbidden();
        $this->actingAs($warehouse)->get($pdfUrl)->assertForbidden();
        $this->actingAs($tokoMajuOwner)->get($pdfUrl)->assertForbidden();
    }

    /**
     * Verify Cashier & WarehouseStaff never see financial widgets, Starter renders 200 without accounting widgets, and multi-tenant data stays strictly isolated.
     */
    public function test_rbac_starter_module_safety_and_multi_tenant_isolation(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $cashier = User::query()->where('email', 'kasir.rusunawa@test.com')->firstOrFail();
        $warehouse = User::query()->where('email', 'gudang.rusunawa@test.com')->firstOrFail();

        /** 1. Cashier gets 200 OK operational POS dashboard with zero financial widgets. */
        $this->actingAs($cashier)
            ->get('/app/'.$rusunawa->slug)
            ->assertOk()
            ->assertSee('Buka Kasir POS')
            ->assertSee('Status Shift Kasir')
            ->assertDontSee('Filter Beranda')
            ->assertDontSee('Atur Tampilan')
            ->assertDontSee('Cetak Beranda (PDF)')
            ->assertDontSee('Saldo Kas & Bank')
            ->assertDontSee('Akun Pantauan (Watchlist Account)');

        $this->assertTrue(StaffOperationalOverviewWidget::canView());
        $this->assertFalse(KledoExecutiveKpiWidget::canView());
        $this->assertFalse(KledoReceivablePayableWidget::canView());
        $this->assertFalse(KledoProfitLossChartWidget::canView());
        $this->assertFalse(KledoCashBankBalancesWidget::canView());
        $this->assertFalse(KledoWatchlistAccountsWidget::canView());

        /** 2. WarehouseStaff gets 200 OK operational inventory/PO dashboard with zero financial widgets. */
        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);

        $this->actingAs($warehouse)
            ->get('/app/'.$rusunawa->slug)
            ->assertOk()
            ->assertSee('Peringatan Stok Menipis')
            ->assertSee('Pesanan Pembelian Menunggu Terima')
            ->assertSee('Penyesuaian Stok')
            ->assertDontSee('Filter Beranda')
            ->assertDontSee('Saldo Kas & Bank')
            ->assertDontSee('Akun Pantauan (Watchlist Account)');

        $this->assertTrue(StaffOperationalOverviewWidget::canView());
        $this->assertFalse(KledoCashBankBalancesWidget::canView());
        $this->assertFalse(KledoWatchlistAccountsWidget::canView());

        /** 3. Starter tenant (0 add-on modules) renders 200 OK hiding Accounting-only widgets cleanly. */
        $starterUser = User::factory()->create(['email' => 'starter-kledo-v2@test.com']);
        $starterCompany = Company::query()->create([
            'name' => 'Warung Starter Mandiri',
            'slug' => 'warung-starter-mandiri',
            'is_active' => true,
        ]);
        $starterCompany->users()->attach($starterUser->getKey());
        CompanySetting::query()->withoutGlobalScopes()->create(['company_id' => $starterCompany->getKey()]);

        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);

        $this->actingAs($starterUser)
            ->get('/app/'.$starterCompany->slug)
            ->assertOk()
            ->assertSee('Total Kas & Bank')
            ->assertSee('Tagihan yang Perlu Diterima')
            ->assertSee('Tagihan yang Perlu Dibayar')
            ->assertSee('Arus Kas')
            ->assertSee('Laba Rugi')
            ->assertDontSee('Saldo Kas & Bank')
            ->assertDontSee('Akun Pantauan (Watchlist Account)');

        $this->assertTrue(KledoExecutiveKpiWidget::canView());
        $this->assertTrue(KledoReceivablePayableWidget::canView());
        $this->assertTrue(KledoCashFlowChartWidget::canView());
        $this->assertTrue(KledoProfitLossChartWidget::canView());
        $this->assertTrue(KledoDivisionBreakdownChartWidget::canView());
        $this->assertTrue(KledoOperationalAlertsWidget::canView());
        $this->assertFalse(KledoCashBankBalancesWidget::canView());
        $this->assertFalse(KledoWatchlistAccountsWidget::canView());

        /** 4. Multi-tenant isolation: Toko Maju orders/metrics never leak into Rusunawa Sejahtera's dashboard. */
        Filament::setTenant(null, isQuiet: true);

        $metricsService = app(KledoDashboardMetricsService::class);
        $rusunawaBefore = $metricsService->getExecutiveKpiSummary($rusunawa)['sales']['amount'];
        $tokoBefore = $metricsService->getExecutiveKpiSummary($tokoMaju)['sales']['amount'];

        $tokoBranch = Branch::query()->withoutGlobalScopes()->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $tokoVariant = ProductVariant::query()->withoutGlobalScopes()->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $tokoOwner = User::query()->where('email', 'owner@test.com')->firstOrFail();

        $tokoOrder = app(OrderCreationService::class)->createOrder(
            company: $tokoMaju,
            branch: $tokoBranch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => (int) $tokoVariant->getKey(), 'qty' => '3.00']],
            contact: null,
            createdBy: $tokoOwner,
            dueDate: now()->addDays(5),
            orderNumber: 'INV-TOKO-ISOLATION-999',
            initialStatus: OrderStatus::Pending,
        );

        $tokoAfter = $metricsService->getExecutiveKpiSummary($tokoMaju)['sales']['amount'];
        $rusunawaAfter = $metricsService->getExecutiveKpiSummary($rusunawa)['sales']['amount'];

        $this->assertSame(bcadd($tokoBefore, (string) $tokoOrder->grand_total, 4), $tokoAfter);
        $this->assertSame($rusunawaBefore, $rusunawaAfter);

        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);

        $this->actingAs($rusunawaOwner)
            ->get('/app/'.$rusunawa->slug)
            ->assertOk()
            ->assertDontSee('Toko Maju')
            ->assertDontSee('INV-TOKO-ISOLATION-999');
    }
}
