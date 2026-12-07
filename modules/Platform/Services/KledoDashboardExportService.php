<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use App\Models\Company;
use Dompdf\Dompdf;
use Dompdf\Options;
use Modules\Accounting\Services\KledoDashboardMetricsService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Generates a print-ready Kledo-style executive Dashboard PDF summary scoped to active tenant filters.
 */
class KledoDashboardExportService
{
    /**
     * Inject KledoDashboardMetricsService and CompanyLogoService for consistent metrics and tenant branding.
     */
    public function __construct(
        private readonly KledoDashboardMetricsService $metricsService,
        private readonly CompanyLogoService $companyLogoService,
    ) {}

    /**
     * Render and stream the filtered Dashboard executive summary PDF via Dompdf.
     *
     * @param  array<string, mixed>  $filters
     */
    public function exportPdf(Company $company, array $filters = []): StreamedResponse
    {
        $resolved = $this->metricsService->resolveFilters($company, $filters);
        $kpi = $this->metricsService->getExecutiveKpiSummary($company, $filters);
        $arAp = $this->metricsService->getReceivablePayableCards($company, $filters);
        $cashFlow = $this->metricsService->getCashFlowChartData($company, $filters);
        $cashBank = $this->metricsService->getCashBankAccountsBreakdown($company, $filters);
        $division = $this->metricsService->getDivisionOrExpenseBreakdown($company, $filters);
        $watchlist = $this->metricsService->getWatchlistAccounts($company, $filters);
        $alerts = $this->metricsService->getOperationalAlerts($company, $filters);

        $html = view('platform::exports.kledo-dashboard-pdf', [
            'companyName' => $company->name,
            'companyLogoDataUri' => $this->companyLogoService->getPdfDataUri($company),
            'filterSummary' => $resolved['filter_summary'],
            'periodLabel' => $resolved['period_label'],
            'generatedAtLabel' => now()->format('d M Y H:i'),
            'kpi' => $kpi,
            'arAp' => $arAp,
            'cashFlow' => $cashFlow,
            'cashBank' => $cashBank,
            'division' => $division,
            'watchlist' => $watchlist,
            'alerts' => $alerts,
        ])->render();

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $pdfBinary = $dompdf->output();
        $filename = 'ringkasan-beranda-'.$company->slug.'-'.$resolved['end_date']->toDateString().'.pdf';

        return response()->streamDownload(
            static function () use ($pdfBinary): void {
                echo $pdfBinary;
            },
            $filename,
            ['Content-Type' => 'application/pdf'],
        );
    }
}
