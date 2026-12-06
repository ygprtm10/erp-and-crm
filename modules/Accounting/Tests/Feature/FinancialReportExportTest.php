<?php

declare(strict_types=1);

namespace Modules\Accounting\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Accounting\Filament\Pages\FinancialReportPage;
use Modules\Accounting\Services\FinancialReportExportService;
use Tests\TestCase;

/**
 * Feature tests verifying Balance Sheet & Cash Flow tabs, PDF/Excel exports, and tenant/module isolation.
 */
class FinancialReportExportTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure FinancialReportExportService outputs valid PDF (%PDF) and XLSX (PK) streams for all 4 report types.
     */
    public function test_export_service_generates_valid_pdf_and_excel_streams_for_all_reports(): void
    {
        $this->seed(DatabaseSeeder::class);

        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $exportService = app(FinancialReportExportService::class);
        $startDate = now()->startOfMonth();
        $endDate = now()->endOfMonth();

        foreach (['trial_balance', 'profit_loss', 'balance_sheet', 'cash_flow'] as $reportType) {
            $pdfResponse = $exportService->exportPdf($tokoMaju, $reportType, $startDate, $endDate);
            $this->assertSame('application/pdf', $pdfResponse->headers->get('content-type'));

            ob_start();
            $pdfResponse->sendContent();
            $pdfBytes = (string) ob_get_clean();
            $this->assertStringStartsWith('%PDF', $pdfBytes);

            $excelResponse = $exportService->exportExcel($tokoMaju, $reportType, $startDate, $endDate);
            $this->assertSame(
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                $excelResponse->headers->get('content-type'),
            );

            ob_start();
            $excelResponse->sendContent();
            $xlsxBytes = (string) ob_get_clean();
            $this->assertStringStartsWith('PK', $xlsxBytes);
        }
    }

    /**
     * Ensure FinancialReportPage displays Balance Sheet & Cash Flow tabs, downloads PDF/XLSX, and blocks unsubscribed tenants (403).
     */
    public function test_financial_report_page_tabs_exports_and_module_gating(): void
    {
        $this->seed(DatabaseSeeder::class);

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $unsubscribedOwner = User::factory()->create(['is_super_admin' => false]);
        $unsubscribedCompany = Company::factory()->create(['slug' => 'tenant-no-acc-report']);
        $unsubscribedCompany->users()->attach($unsubscribedOwner->getKey(), ['is_owner' => true]);

        $this->actingAs($owner1);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        $endDateString = now()->endOfMonth()->toDateString();

        /** Switch to Balance Sheet & Cash Flow tabs and trigger both PDF & Excel exports. */
        Livewire::test(FinancialReportPage::class)
            ->call('setActiveTab', 'balance_sheet')
            ->assertSee('Neraca (Balance Sheet)')
            ->assertSee('Laba / Rugi Berjalan')
            ->assertSee('Seimbang / Balanced')
            ->callAction('exportPdf')
            ->assertFileDownloaded("neraca-{$tokoMaju->slug}-{$endDateString}.pdf")
            ->callAction('exportExcel')
            ->assertFileDownloaded("neraca-{$tokoMaju->slug}-{$endDateString}.xlsx")
            ->call('setActiveTab', 'cash_flow')
            ->assertSee('Laporan Arus Kas')
            ->assertSee('Terekonsiliasi')
            ->callAction('exportPdf')
            ->assertFileDownloaded("arus-kas-{$tokoMaju->slug}-{$endDateString}.pdf")
            ->callAction('exportExcel')
            ->assertFileDownloaded("arus-kas-{$tokoMaju->slug}-{$endDateString}.xlsx");

        $this->flushSession();

        /** Ensure unsubscribed tenant (no accounting module) is denied with 403 Forbidden. */
        $this->actingAs($unsubscribedOwner);
        Filament::setTenant($unsubscribedCompany, isQuiet: true);

        $this->get(FinancialReportPage::getUrl(['tenant' => $unsubscribedCompany]))->assertForbidden();
    }

    /**
     * Ensure protected HTTP export endpoints stream PDF & XLSX for Owner/FinanceAdmin (including P&L Tag filter and AR/AP Aging) and reject unauthorized roles & unsubscribed tenants (403).
     */
    public function test_http_export_routes_enforce_rbac_module_gating_and_filters(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $financeAdmin = User::query()->where('email', 'keuangan.rusunawa@test.com')->firstOrFail();
        $cashier = User::query()->where('email', 'kasir.rusunawa@test.com')->firstOrFail();
        $warehouse = User::query()->where('email', 'gudang.rusunawa@test.com')->firstOrFail();
        $otherOwner = User::query()->where('email', 'owner@test.com')->firstOrFail();

        $warungTagId = \Modules\Core\Models\Tag::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->where('slug', 'warung')
            ->value('id');

        $startDate = now()->startOfMonth()->toDateString();
        $endDate = now()->endOfMonth()->toDateString();

        $queries = [
            ['report' => 'profit_and_loss', 'start_date' => $startDate, 'end_date' => $endDate],
            ['report' => 'profit_and_loss', 'start_date' => $startDate, 'end_date' => $endDate, 'tag_id' => $warungTagId],
            ['report' => 'receivables_aging', 'as_of_date' => $endDate, 'tag_id' => $warungTagId],
            ['report' => 'payables_aging', 'as_of_date' => $endDate, 'tag_id' => $warungTagId],
        ];

        foreach ([$owner, $financeAdmin] as $allowedUser) {
            foreach ($queries as $query) {
                $pdfUrl = route('accounting.reports.export.pdf', array_merge(['company' => $rusunawa->slug], $query));
                $pdfResp = $this->actingAs($allowedUser)->get($pdfUrl);
                $pdfResp->assertOk();
                $pdfResp->assertHeader('content-type', 'application/pdf');
                $this->assertStringStartsWith('%PDF-', $pdfResp->streamedContent());

                $excelUrl = route('accounting.reports.export.excel', array_merge(['company' => $rusunawa->slug], $query));
                $excelResp = $this->actingAs($allowedUser)->get($excelUrl);
                $excelResp->assertOk();
                $excelResp->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
                $this->assertStringStartsWith('PK', $excelResp->streamedContent());
            }
        }

        /** Cashier, WarehouseStaff, and other-tenant owners must receive 403 Forbidden. */
        $protectedPdf = route('accounting.reports.export.pdf', ['company' => $rusunawa->slug, 'report' => 'profit_and_loss']);
        $protectedExcel = route('accounting.reports.export.excel', ['company' => $rusunawa->slug, 'report' => 'receivables_aging']);

        foreach ([$cashier, $warehouse, $otherOwner] as $deniedUser) {
            $this->actingAs($deniedUser)->get($protectedPdf)->assertForbidden();
            $this->actingAs($deniedUser)->get($protectedExcel)->assertForbidden();
        }

        /** Tenant without accounting module must receive 403 Forbidden even for its Owner. */
        $noAccOwner = User::factory()->create(['is_super_admin' => false]);
        $noAccCompany = Company::factory()->create(['slug' => 'tenant-no-acc-http-export']);
        $noAccCompany->users()->attach($noAccOwner->getKey(), ['is_owner' => true]);

        $this->actingAs($noAccOwner)
            ->get(route('accounting.reports.export.pdf', ['company' => $noAccCompany->slug, 'report' => 'profit_and_loss']))
            ->assertForbidden();
    }
}
