<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Filament\App\Widgets\KledoCashBankBalancesWidget;
use App\Filament\App\Widgets\KledoCashFlowChartWidget;
use App\Filament\App\Widgets\KledoExecutiveKpiWidget;
use App\Filament\App\Widgets\KledoOperationalAlertsWidget;
use App\Filament\App\Widgets\KledoProfitLossChartWidget;
use App\Filament\App\Widgets\KledoWatchlistAccountsWidget;
use App\Filament\App\Widgets\StaffOperationalOverviewWidget;
use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Accounting\Filament\Pages\CashBankPage;
use Modules\Accounting\Filament\Pages\FinancialReportPage;
use Modules\Accounting\Filament\Resources\AccountResource;
use Modules\Accounting\Filament\Resources\ExpenseResource;
use Modules\Accounting\Filament\Resources\JournalResource;
use Modules\Accounting\Models\Account;
use Modules\Core\Filament\Resources\ContactResource;
use Modules\Core\Filament\Resources\InventoryStockResource;
use Modules\Core\Filament\Resources\ProductResource;
use Modules\Core\Filament\Resources\StockAdjustmentResource;
use Modules\Core\Filament\Resources\TagResource;
use Modules\Platform\Enums\CompanyRole;
use Modules\Platform\Filament\Tenant\Pages\ActiveModulesPage;
use Modules\Platform\Filament\Tenant\Pages\CompanySettingsPage;
use Modules\Platform\Filament\Tenant\Resources\CompanyStaffResource;
use Modules\Transaction\Filament\Pages\PosCashierPage;
use Modules\Transaction\Filament\Resources\OrderResource;
use Modules\Transaction\Filament\Resources\PaymentVerificationResource;
use Modules\Transaction\Filament\Resources\PosShiftResource;
use Modules\Transaction\Filament\Resources\PurchaseBillResource;
use Modules\Transaction\Filament\Resources\PurchaseBillResource\Pages\ViewPurchaseBill;
use Modules\Transaction\Filament\Resources\PurchaseOrderResource;
use Modules\Transaction\Filament\Resources\PurchaseReturnResource;
use Modules\Transaction\Filament\Resources\RecurringInvoiceResource;
use Modules\Transaction\Filament\Resources\SalesQuoteResource;
use Modules\Transaction\Filament\Resources\SalesReturnResource;
use Modules\Transaction\Models\PurchaseBill;
use Modules\Transaction\Services\PurchaseBillService;
use Tests\TestCase;

/**
 * Verifies strict server-side multi-tenant RBAC enforcement across Owner, FinanceAdmin, WarehouseStaff, and Cashier roles.
 */
class TenantRbacAuthorizationTest extends TestCase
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
     * Verify Owner has full HTTP 200 access across all operational, financial, POS, settings, and staff pages.
     */
    public function test_owner_has_full_access_to_all_tenant_modules_pos_settings_and_staff(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();

        $this->assertSame(CompanyRole::Owner, $owner->roleForCompany($rusunawa));
        $this->assertTrue($owner->isCompanyOwner($rusunawa));

        $this->actingAs($owner)
            ->get('/app/'.$rusunawa->slug)
            ->assertOk()
            ->assertSee('Total Kas & Bank')
            ->assertSee('Estimasi Laba Bersih')
            ->assertSee('Pemilik Usaha');

        $this->assertTrue(KledoExecutiveKpiWidget::canView());
        $this->assertTrue(KledoCashFlowChartWidget::canView());
        $this->assertTrue(KledoProfitLossChartWidget::canView());
        $this->assertTrue(KledoCashBankBalancesWidget::canView());
        $this->assertTrue(KledoWatchlistAccountsWidget::canView());
        $this->assertTrue(KledoOperationalAlertsWidget::canView());
        $this->assertFalse(StaffOperationalOverviewWidget::canView());

        $allowedUrls = [
            PosCashierPage::getUrl(panel: 'pos', tenant: $rusunawa),
            CashBankPage::getUrl(panel: 'app', tenant: $rusunawa),
            FinancialReportPage::getUrl(panel: 'app', tenant: $rusunawa),
            CompanySettingsPage::getUrl(panel: 'app', tenant: $rusunawa),
            ActiveModulesPage::getUrl(panel: 'app', tenant: $rusunawa),
            CompanyStaffResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            InventoryStockResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            StockAdjustmentResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            PurchaseBillResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            SalesReturnResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            PurchaseReturnResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
        ];

        foreach ($allowedUrls as $url) {
            $this->actingAs($owner)->get($url)->assertOk();
        }
    }

    /**
     * Verify Cashier can access POS, basic sales, shifts, and contacts while receiving 403 on financial, purchasing, inventory, settings, and staff routes.
     */
    public function test_cashier_can_use_pos_and_basic_sales_but_is_forbidden_from_financial_purchasing_inventory_and_settings(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $cashier = User::query()->where('email', 'kasir.rusunawa@test.com')->firstOrFail();

        $this->assertSame(CompanyRole::Cashier, $cashier->roleForCompany($rusunawa));

        /** Dashboard renders operational welcome widget with ZERO financial KPI numbers. */
        $this->actingAs($cashier)
            ->get('/app/'.$rusunawa->slug)
            ->assertOk()
            ->assertSee('Kasir Warung Rusunawa')
            ->assertSee('Buka Kasir POS')
            ->assertDontSee('Total Kas & Bank')
            ->assertDontSee('Estimasi Laba Bersih')
            ->assertDontSee('Akun Pantauan (Watchlist Account)');

        $this->assertFalse(KledoExecutiveKpiWidget::canView());
        $this->assertFalse(KledoCashFlowChartWidget::canView());
        $this->assertFalse(KledoProfitLossChartWidget::canView());
        $this->assertFalse(KledoCashBankBalancesWidget::canView());
        $this->assertFalse(KledoWatchlistAccountsWidget::canView());
        $this->assertFalse(KledoOperationalAlertsWidget::canView());
        $this->assertTrue(StaffOperationalOverviewWidget::canView());

        /** Sidebar must show ONLY Cashier-allowed groups and items. */
        $navigation = $this->extractNavigationMap(Filament::getNavigation());
        $this->assertSame(
            [
                '__ungrouped__' => ['Dashboard'],
                'Penjualan' => ['Tagihan Penjualan', 'Verifikasi Pembayaran', 'Retur Penjualan'],
                'Kasir POS' => ['Buka Kasir POS', 'Shift Kasir'],
                'Kontak' => ['Kontak'],
            ],
            $navigation,
        );

        /** Allowed routes return 200 OK. */
        $allowedUrls = [
            PosCashierPage::getUrl(panel: 'pos', tenant: $rusunawa),
            OrderResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            PaymentVerificationResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            SalesReturnResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            PosShiftResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            ContactResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
        ];

        foreach ($allowedUrls as $url) {
            $this->actingAs($cashier)->get($url)->assertOk();
        }

        /** Forbidden routes MUST return 403 Forbidden on direct URL access. */
        $forbiddenUrls = [
            CashBankPage::getUrl(panel: 'app', tenant: $rusunawa),
            FinancialReportPage::getUrl(panel: 'app', tenant: $rusunawa),
            JournalResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            AccountResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            ExpenseResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            PurchaseOrderResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            PurchaseBillResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            PurchaseReturnResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            InventoryStockResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            StockAdjustmentResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            SalesQuoteResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            RecurringInvoiceResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            CompanySettingsPage::getUrl(panel: 'app', tenant: $rusunawa),
            ActiveModulesPage::getUrl(panel: 'app', tenant: $rusunawa),
            CompanyStaffResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            TagResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
        ];

        foreach ($forbiddenUrls as $url) {
            $this->actingAs($cashier)->get($url)->assertForbidden();
        }
    }

    /**
     * Verify FinanceAdmin accesses financial dashboard, accounting, cash & bank, AP payments, and sales while blocked from POS, inventory, settings, and staff.
     */
    public function test_finance_admin_accesses_financial_and_ap_workflows_but_is_forbidden_from_pos_inventory_and_owner_settings(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $financeAdmin = User::query()->where('email', 'keuangan.rusunawa@test.com')->firstOrFail();

        $this->assertSame(CompanyRole::FinanceAdmin, $financeAdmin->roleForCompany($rusunawa));

        $this->actingAs($financeAdmin)
            ->get('/app/'.$rusunawa->slug)
            ->assertOk()
            ->assertSee('Total Kas & Bank')
            ->assertSee('Estimasi Laba Bersih');

        /** Sidebar must hide Buka Kasir POS, Stok & Inventori, Penyesuaian Stok, and Owner settings/staff while keeping Shift Kasir & Tag / Divisi. */
        $navigation = $this->extractNavigationMap(Filament::getNavigation());
        $this->assertSame(['Shift Kasir'], $navigation['Kasir POS'] ?? []);
        $this->assertSame(['Tag / Divisi'], $navigation['Langganan & Pengaturan'] ?? []);
        $this->assertNotContains('Stok & Inventori', $navigation['Produk & Inventori'] ?? []);
        $this->assertNotContains('Penyesuaian Stok', $navigation['Produk & Inventori'] ?? []);

        $allowedUrls = [
            CashBankPage::getUrl(panel: 'app', tenant: $rusunawa),
            FinancialReportPage::getUrl(panel: 'app', tenant: $rusunawa),
            ExpenseResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            SalesQuoteResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            RecurringInvoiceResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            SalesReturnResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            PurchaseBillResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            PurchaseReturnResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            PosShiftResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            TagResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
        ];

        foreach ($allowedUrls as $url) {
            $this->actingAs($financeAdmin)->get($url)->assertOk();
        }

        /** FinanceAdmin is allowed to record AP payment against an open Purchase Bill. */
        $unpaidBill = PurchaseBill::query()
            ->withoutGlobalScopes()
            ->where('company_id', $rusunawa->getKey())
            ->where('bill_number', 'BILL-RSN-002')
            ->firstOrFail();
        $bankAccount = Account::query()
            ->withoutGlobalScopes()
            ->where('company_id', $rusunawa->getKey())
            ->where('code', '1102')
            ->firstOrFail();

        $payment = app(PurchaseBillService::class)->recordPayment($unpaidBill, $financeAdmin, [
            'payment_account_id' => (int) $bankAccount->getKey(),
            'payment_date' => now()->toDateString(),
            'amount' => '25000.0000',
            'reference_number' => 'FIN-AP-001',
        ]);
        $this->assertSame('25000.0000', (string) $payment->amount);

        /** Forbidden routes return 403 Forbidden. */
        $forbiddenUrls = [
            PosCashierPage::getUrl(panel: 'pos', tenant: $rusunawa),
            InventoryStockResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            StockAdjustmentResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            CompanySettingsPage::getUrl(panel: 'app', tenant: $rusunawa),
            ActiveModulesPage::getUrl(panel: 'app', tenant: $rusunawa),
            CompanyStaffResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
        ];

        foreach ($forbiddenUrls as $url) {
            $this->actingAs($financeAdmin)->get($url)->assertForbidden();
        }
    }

    /**
     * Verify WarehouseStaff accesses inventory, catalog, and purchasing documents while blocked from POS, finance, sales, and AP payment/cancellation actions.
     */
    public function test_warehouse_staff_accesses_inventory_and_purchasing_but_is_forbidden_from_pos_finance_and_ap_payment_actions(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $warehouse = User::query()->where('email', 'gudang.rusunawa@test.com')->firstOrFail();

        $this->assertSame(CompanyRole::WarehouseStaff, $warehouse->roleForCompany($rusunawa));

        $this->actingAs($warehouse)
            ->get('/app/'.$rusunawa->slug)
            ->assertOk()
            ->assertSee('Staf Gudang Rusunawa')
            ->assertSee('Stok & Inventori')
            ->assertDontSee('Total Kas & Bank')
            ->assertDontSee('Estimasi Laba Bersih');

        /** Sidebar must show ONLY WarehouseStaff-allowed groups. */
        $navigation = $this->extractNavigationMap(Filament::getNavigation());
        $this->assertSame(
            [
                '__ungrouped__' => ['Dashboard'],
                'Pembelian' => ['Pesanan Pembelian', 'Tagihan Pembelian', 'Retur Pembelian'],
                'Produk & Inventori' => ['Produk & Jasa', 'Kategori', 'Stok & Inventori', 'Penyesuaian Stok', 'Cabang & Gudang', 'Voucher & Promo'],
                'Kontak' => ['Kontak'],
            ],
            $navigation,
        );

        $allowedUrls = [
            InventoryStockResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            StockAdjustmentResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            ProductResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            PurchaseOrderResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            PurchaseBillResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            PurchaseReturnResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            ContactResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
        ];

        foreach ($allowedUrls as $url) {
            $this->actingAs($warehouse)->get($url)->assertOk();
        }

        $forbiddenUrls = [
            PosCashierPage::getUrl(panel: 'pos', tenant: $rusunawa),
            CashBankPage::getUrl(panel: 'app', tenant: $rusunawa),
            FinancialReportPage::getUrl(panel: 'app', tenant: $rusunawa),
            ExpenseResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            OrderResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            SalesReturnResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
            CompanySettingsPage::getUrl(panel: 'app', tenant: $rusunawa),
            CompanyStaffResource::getUrl('index', ['tenant' => $rusunawa], panel: 'app'),
        ];

        foreach ($forbiddenUrls as $url) {
            $this->actingAs($warehouse)->get($url)->assertForbidden();
        }

        /** Action-level & service-level server guard: WarehouseStaff cannot see or execute recordPayment / cancelBill. */
        $unpaidBill = PurchaseBill::query()
            ->withoutGlobalScopes()
            ->where('company_id', $rusunawa->getKey())
            ->where('bill_number', 'BILL-RSN-002')
            ->firstOrFail();

        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);
        $this->actingAs($warehouse);

        Livewire::test(ViewPurchaseBill::class, ['record' => $unpaidBill->getKey()])
            ->assertActionHidden('recordPayment')
            ->assertActionHidden('cancelBill');

        $bankAccount = Account::query()
            ->withoutGlobalScopes()
            ->where('company_id', $rusunawa->getKey())
            ->where('code', '1102')
            ->firstOrFail();

        $paymentDenied = false;
        try {
            app(PurchaseBillService::class)->recordPayment($unpaidBill, $warehouse, [
                'payment_account_id' => (int) $bankAccount->getKey(),
                'payment_date' => now()->toDateString(),
                'amount' => '10000.0000',
            ]);
        } catch (AuthorizationException) {
            $paymentDenied = true;
        }
        $this->assertTrue($paymentDenied, 'WarehouseStaff must be blocked from recording AP payments.');

        $cancelDenied = false;
        try {
            app(PurchaseBillService::class)->cancelBill($unpaidBill, $warehouse, 'Unauthorized cancel attempt');
        } catch (AuthorizationException) {
            $cancelDenied = true;
        }
        $this->assertTrue($cancelDenied, 'WarehouseStaff must be blocked from cancelling purchase bills.');
    }

    /**
     * Flatten Filament navigation groups into [groupLabel => [itemLabels...]].
     *
     * @param  array<int, NavigationGroup>  $groups
     * @return array<string, list<string>>
     */
    private function extractNavigationMap(array $groups): array
    {
        $map = [];

        foreach ($groups as $group) {
            $groupLabel = $group->getLabel() ?? '__ungrouped__';
            $labels = [];

            foreach ($group->getItems() as $item) {
                if ($item instanceof NavigationItem) {
                    $labels[] = $item->getLabel();
                }
            }

            if ($labels !== []) {
                $map[$groupLabel] = $labels;
            }
        }

        return $map;
    }
}

