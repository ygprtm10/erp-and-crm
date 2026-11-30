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
}
