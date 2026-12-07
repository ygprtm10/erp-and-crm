<?php

declare(strict_types=1);

namespace Modules\Accounting\Services;

use App\Models\Company;
use Carbon\CarbonInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use InvalidArgumentException;
use Modules\Core\Models\Tag;
use Modules\Platform\Services\CompanyLogoService;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Generates downloadable PDF (Dompdf) and Excel .xlsx (OpenSpout) exports for Accounting reports.
 */
class FinancialReportExportService
{
    private const MONEY_SCALE = 4;

    /**
     * Inject FinancialReportService to compute consistent posted financial statement data.
     */
    public function __construct(
        private readonly FinancialReportService $reportService,
    ) {}

    /**
     * Render and stream a formal PDF financial report via Dompdf.
     */
    public function exportPdf(
        Company $company,
        string $reportType,
        CarbonInterface $startDate,
        CarbonInterface $endDate,
        ?int $tagId = null,
    ): StreamedResponse {
        $dataset = $this->buildDataset($company, $reportType, $startDate, $endDate, $tagId);
        $filename = "{$dataset['file_slug']}-{$company->slug}-{$endDate->toDateString()}.pdf";

        $html = view('accounting::exports.financial-report-pdf', [
            'company_name' => $dataset['company_name'],
            'company_logo_data_uri' => app(CompanyLogoService::class)->getPdfDataUri($company),
            'report_title' => $dataset['report_title'],
            'period_label' => $dataset['period_label'],
            'generated_at_label' => $dataset['generated_at_label'],
            'status_badge_label' => $dataset['status_badge_label'],
            'status_is_positive' => $dataset['status_is_positive'],
            'sections' => $dataset['pdf_sections'],
            'summary_rows' => $dataset['pdf_summary_rows'],
        ])->render();

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $pdfBinary = $dompdf->output();

        return response()->streamDownload(
            static function () use ($pdfBinary): void {
                echo $pdfBinary;
            },
            $filename,
            ['Content-Type' => 'application/pdf'],
        );
    }

    /**
     * Generate and stream an Excel .xlsx financial report via OpenSpout Writer.
     */
    public function exportExcel(
        Company $company,
        string $reportType,
        CarbonInterface $startDate,
        CarbonInterface $endDate,
        ?int $tagId = null,
    ): StreamedResponse {
        $dataset = $this->buildDataset($company, $reportType, $startDate, $endDate, $tagId);
        $filename = "{$dataset['file_slug']}-{$company->slug}-{$endDate->toDateString()}.xlsx";

        $tempBase = tempnam(sys_get_temp_dir(), 'acc_xlsx_');
        $tempPath = $tempBase !== false ? $tempBase.'.xlsx' : sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('acc_', true).'.xlsx';

        if ($tempBase !== false && file_exists($tempBase)) {
            @unlink($tempBase);
        }

        $writer = new Writer;
        $writer->openToFile($tempPath);

        $writer->addRow(Row::fromValues([$dataset['company_name']]));
        $writer->addRow(Row::fromValues([$dataset['report_title']]));
        $writer->addRow(Row::fromValues([$dataset['period_label']]));
        $writer->addRow(Row::fromValues([]));

        foreach ($dataset['excel_sections'] as $section) {
            $writer->addRow(Row::fromValues([$section['heading']]));
            $writer->addRow(Row::fromValues($section['columns']));

            foreach ($section['rows'] as $row) {
                $writer->addRow(Row::fromValues($row));
            }

            if ($section['total_row'] !== null) {
                $writer->addRow(Row::fromValues($section['total_row']));
            }

            $writer->addRow(Row::fromValues([]));
        }

        if ($dataset['excel_summary_rows'] !== []) {
            foreach ($dataset['excel_summary_rows'] as $summaryRow) {
                $writer->addRow(Row::fromValues($summaryRow));
            }
        }

        $writer->close();

        return response()->streamDownload(
            static function () use ($tempPath): void {
                if (file_exists($tempPath)) {
                    readfile($tempPath);
                    @unlink($tempPath);
                }
            },
            $filename,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    /**
     * Build a unified export dataset shared across PDF and Excel renderers for all 4 report types.
     *
     * @return array{
     *     company_name: string,
     *     report_title: string,
     *     file_slug: string,
     *     period_label: string,
     *     generated_at_label: string,
     *     status_badge_label: string|null,
     *     status_is_positive: bool,
     *     pdf_sections: list<array{heading: string, columns: list<string>, right_align_from: int, rows: list<list<string>>, total_row: list<string>|null}>,
     *     pdf_summary_rows: list<array{label: string, value: string}>,
     *     excel_sections: list<array{heading: string, columns: list<string>, rows: list<list<string>>, total_row: list<string>|null}>,
     *     excel_summary_rows: list<list<string>>
     * }
     */
    private function buildDataset(
        Company $company,
        string $reportType,
        CarbonInterface $startDate,
        CarbonInterface $endDate,
        ?int $tagId = null,
    ): array {
        return match ($reportType) {
            'trial_balance' => $this->buildTrialBalanceDataset($company, $startDate, $endDate),
            'profit_loss', 'profit_and_loss' => $this->buildProfitLossDataset($company, $startDate, $endDate, $tagId),
            'balance_sheet' => $this->buildBalanceSheetDataset($company, $endDate),
            'cash_flow' => $this->buildCashFlowDataset($company, $startDate, $endDate),
            'receivables_aging' => $this->buildAgingDataset($company, $endDate, $tagId, isReceivables: true),
            'payables_aging' => $this->buildAgingDataset($company, $endDate, $tagId, isReceivables: false),
            default => throw new InvalidArgumentException("Unsupported financial report type [{$reportType}]."),
        };
    }

    /**
     * Format AR or AP Aging data into unified PDF and Excel export sections.
     *
     * @return array<string, mixed>
     */
    private function buildAgingDataset(
        Company $company,
        CarbonInterface $asOfDate,
        ?int $tagId,
        bool $isReceivables,
    ): array {
        $report = $isReceivables
            ? $this->reportService->getReceivablesAging($company, $asOfDate, $tagId)
            : $this->reportService->getPayablesAging($company, $asOfDate, $tagId);

        $title = $isReceivables ? 'Laporan Umur Piutang (AR Aging)' : 'Laporan Umur Utang (AP Aging)';
        $entityHeader = $isReceivables ? 'Pelanggan' : 'Supplier';

        $tagName = $this->resolveTagName($company, $tagId);
        $periodLabel = 'Per Tanggal '.$asOfDate->format('d M Y');
        if ($tagName !== null) {
            $periodLabel .= ' • Tag / Divisi: '.$tagName;
        }

        $pdfRows = array_map(fn (array $row): array => [
            $row['contact_name'],
            $this->formatRupiah($row['current']),
            $this->formatRupiah($row['days_1_30']),
            $this->formatRupiah($row['days_31_60']),
            $this->formatRupiah($row['days_61_90']),
            $this->formatRupiah($row['days_over_90']),
            $this->formatRupiah($row['total']),
        ], $report['rows']);

        $excelRows = array_map(fn (array $row): array => [
            $row['contact_name'],
            $this->formatExcelDecimal($row['current']),
            $this->formatExcelDecimal($row['days_1_30']),
            $this->formatExcelDecimal($row['days_31_60']),
            $this->formatExcelDecimal($row['days_61_90']),
            $this->formatExcelDecimal($row['days_over_90']),
            $this->formatExcelDecimal($row['total']),
        ], $report['rows']);

        $totals = $report['totals'];

        return [
            'company_name' => $company->name,
            'report_title' => $title,
            'file_slug' => $isReceivables ? 'umur-piutang' : 'umur-utang',
            'period_label' => $periodLabel,
            'generated_at_label' => now()->format('d M Y H:i'),
            'status_badge_label' => 'Total: '.$this->formatRupiah($totals['total']),
            'status_is_positive' => true,
            'pdf_sections' => [[
                'heading' => $title,
                'columns' => [$entityHeader, 'Belum JT', '1–30 Hr', '31–60 Hr', '61–90 Hr', '> 90 Hr', 'Total'],
                'right_align_from' => 1,
                'rows' => $pdfRows,
                'total_row' => [
                    'Total Keseluruhan',
                    $this->formatRupiah($totals['current']),
                    $this->formatRupiah($totals['days_1_30']),
                    $this->formatRupiah($totals['days_31_60']),
                    $this->formatRupiah($totals['days_61_90']),
                    $this->formatRupiah($totals['days_over_90']),
                    $this->formatRupiah($totals['total']),
                ],
            ]],
            'pdf_summary_rows' => [],
            'excel_sections' => [[
                'heading' => $title,
                'columns' => [$entityHeader, 'Belum Jatuh Tempo', '1-30 Hari', '31-60 Hari', '61-90 Hari', '> 90 Hari', 'Total'],
                'rows' => $excelRows,
                'total_row' => [
                    'Total Keseluruhan',
                    $this->formatExcelDecimal($totals['current']),
                    $this->formatExcelDecimal($totals['days_1_30']),
                    $this->formatExcelDecimal($totals['days_31_60']),
                    $this->formatExcelDecimal($totals['days_61_90']),
                    $this->formatExcelDecimal($totals['days_over_90']),
                    $this->formatExcelDecimal($totals['total']),
                ],
            ]],
            'excel_summary_rows' => [],
        ];
    }

    /**
     * Format Trial Balance data for PDF and Excel export.
     *
     * @return array<string, mixed>
     */
    private function buildTrialBalanceDataset(Company $company, CarbonInterface $startDate, CarbonInterface $endDate): array
    {
        $report = $this->reportService->getTrialBalance($company, $startDate, $endDate);

        $pdfRows = array_map(fn (array $row): array => [
            $row['code'],
            $row['name'],
            $this->formatRupiah($row['total_debit']),
            $this->formatRupiah($row['total_credit']),
            $this->formatRupiah($row['ending_balance']),
        ], $report->rows);

        $excelRows = array_map(fn (array $row): array => [
            $row['code'],
            $row['name'],
            $this->formatExcelDecimal($row['total_debit']),
            $this->formatExcelDecimal($row['total_credit']),
            $this->formatExcelDecimal($row['ending_balance']),
        ], $report->rows);

        return [
            'company_name' => $company->name,
            'report_title' => 'Neraca Saldo (Trial Balance)',
            'file_slug' => 'neraca-saldo',
            'period_label' => 'Periode '.$startDate->format('d M Y').' s/d '.$endDate->format('d M Y'),
            'generated_at_label' => now()->format('d M Y H:i'),
            'status_badge_label' => $report->isBalanced ? 'Seimbang / Balanced' : 'Tidak Seimbang',
            'status_is_positive' => $report->isBalanced,
            'pdf_sections' => [[
                'heading' => 'Daftar Saldo Akun Buku Besar',
                'columns' => ['Kode', 'Nama Akun', 'Debit', 'Kredit', 'Saldo Akhir'],
                'right_align_from' => 2,
                'rows' => $pdfRows,
                'total_row' => ['Total Keseluruhan', '', $this->formatRupiah($report->totalDebit), $this->formatRupiah($report->totalCredit), ''],
            ]],
            'pdf_summary_rows' => [],
            'excel_sections' => [[
                'heading' => 'Daftar Saldo Akun Buku Besar',
                'columns' => ['Kode', 'Nama Akun', 'Debit (IDR)', 'Kredit (IDR)', 'Saldo Akhir (IDR)'],
                'rows' => $excelRows,
                'total_row' => ['Total Keseluruhan', '', $this->formatExcelDecimal($report->totalDebit), $this->formatExcelDecimal($report->totalCredit), ''],
            ]],
            'excel_summary_rows' => [],
        ];
    }

    /**
     * Format Profit & Loss statement data for PDF and Excel export.
     *
     * @return array<string, mixed>
     */
    private function buildProfitLossDataset(
        Company $company,
        CarbonInterface $startDate,
        CarbonInterface $endDate,
        ?int $tagId = null,
    ): array {
        $report = $this->reportService->getProfitAndLoss($company, $startDate, $endDate, $tagId);
        $isProfit = bccomp($report->netProfit, '0.0000', self::MONEY_SCALE) >= 0;

        $tagName = $tagId !== null
            ? Tag::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $company->getKey())
                ->whereKey($tagId)
                ->value('name')
            : null;

        $periodLabel = 'Periode '.$startDate->format('d M Y').' s/d '.$endDate->format('d M Y');
        if (is_string($tagName) && $tagName !== '') {
            $periodLabel .= ' • Tag / Divisi: '.$tagName;
        }

        $pdfRevenues = array_map(fn (array $row): array => [$row['code'], $row['name'], $this->formatRupiah($row['amount'])], $report->revenues);
        $pdfExpenses = array_map(fn (array $row): array => [$row['code'], $row['name'], $this->formatRupiah($row['amount'])], $report->expenses);

        $excelRevenues = array_map(fn (array $row): array => [$row['code'], $row['name'], $this->formatExcelDecimal($row['amount'])], $report->revenues);
        $excelExpenses = array_map(fn (array $row): array => [$row['code'], $row['name'], $this->formatExcelDecimal($row['amount'])], $report->expenses);

        return [
            'company_name' => $company->name,
            'report_title' => 'Laporan Laba Rugi (Profit & Loss)',
            'file_slug' => 'laba-rugi',
            'period_label' => $periodLabel,
            'generated_at_label' => now()->format('d M Y H:i'),
            'status_badge_label' => $isProfit ? 'Surplus / Laba Bersih' : 'Defisit / Rugi Bersih',
            'status_is_positive' => $isProfit,
            'pdf_sections' => [
                [
                    'heading' => 'Pendapatan (Revenue)',
                    'columns' => ['Kode', 'Nama Akun', 'Nominal'],
                    'right_align_from' => 2,
                    'rows' => $pdfRevenues,
                    'total_row' => ['Total Pendapatan', '', $this->formatRupiah($report->totalRevenue)],
                ],
                [
                    'heading' => 'Beban & HPP (Expenses)',
                    'columns' => ['Kode', 'Nama Akun', 'Nominal'],
                    'right_align_from' => 2,
                    'rows' => $pdfExpenses,
                    'total_row' => ['Total Beban & HPP', '', $this->formatRupiah($report->totalExpense)],
                ],
            ],
            'pdf_summary_rows' => [
                ['label' => 'Laba / Rugi Bersih', 'value' => $this->formatRupiah($report->netProfit)],
            ],
            'excel_sections' => [
                [
                    'heading' => 'Pendapatan (Revenue)',
                    'columns' => ['Kode', 'Nama Akun', 'Nominal (IDR)'],
                    'rows' => $excelRevenues,
                    'total_row' => ['Total Pendapatan', '', $this->formatExcelDecimal($report->totalRevenue)],
                ],
                [
                    'heading' => 'Beban & HPP (Expenses)',
                    'columns' => ['Kode', 'Nama Akun', 'Nominal (IDR)'],
                    'rows' => $excelExpenses,
                    'total_row' => ['Total Beban & HPP', '', $this->formatExcelDecimal($report->totalExpense)],
                ],
            ],
            'excel_summary_rows' => [
                ['Laba / Rugi Bersih (IDR)', '', $this->formatExcelDecimal($report->netProfit)],
            ],
        ];
    }

    /**
     * Format Balance Sheet (Neraca) data for PDF and Excel export.
     *
     * @return array<string, mixed>
     */
    private function buildBalanceSheetDataset(Company $company, CarbonInterface $asOfDate): array
    {
        $report = $this->reportService->getBalanceSheet((int) $company->getKey(), $asOfDate);

        $mapPdf = fn (array $rows): array => array_map(
            fn (array $row): array => [$row['code'], $row['name'], $this->formatRupiah($row['amount'])],
            $rows,
        );
        $mapExcel = fn (array $rows): array => array_map(
            fn (array $row): array => [$row['code'], $row['name'], $this->formatExcelDecimal($row['amount'])],
            $rows,
        );

        return [
            'company_name' => $company->name,
            'report_title' => 'Neraca (Balance Sheet)',
            'file_slug' => 'neraca',
            'period_label' => 'Posisi Per Tanggal '.$asOfDate->format('d M Y'),
            'generated_at_label' => now()->format('d M Y H:i'),
            'status_badge_label' => $report['is_balanced'] ? 'Seimbang / Balanced' : 'Tidak Seimbang',
            'status_is_positive' => $report['is_balanced'],
            'pdf_sections' => [
                [
                    'heading' => 'Aset (Assets)',
                    'columns' => ['Kode', 'Nama Akun', 'Saldo'],
                    'right_align_from' => 2,
                    'rows' => $mapPdf($report['assets']),
                    'total_row' => ['Total Aset', '', $this->formatRupiah($report['total_assets'])],
                ],
                [
                    'heading' => 'Kewajiban (Liabilities)',
                    'columns' => ['Kode', 'Nama Akun', 'Saldo'],
                    'right_align_from' => 2,
                    'rows' => $mapPdf($report['liabilities']),
                    'total_row' => ['Total Kewajiban', '', $this->formatRupiah($report['total_liabilities'])],
                ],
                [
                    'heading' => 'Ekuitas & Laba Berjalan (Equity)',
                    'columns' => ['Kode', 'Nama Akun', 'Saldo'],
                    'right_align_from' => 2,
                    'rows' => $mapPdf($report['equity']),
                    'total_row' => ['Total Ekuitas', '', $this->formatRupiah($report['total_equity'])],
                ],
            ],
            'pdf_summary_rows' => [
                ['label' => 'Total Aset', 'value' => $this->formatRupiah($report['total_assets'])],
                ['label' => 'Total Kewajiban + Ekuitas', 'value' => $this->formatRupiah($report['total_liabilities_and_equity'])],
            ],
            'excel_sections' => [
                [
                    'heading' => 'Aset (Assets)',
                    'columns' => ['Kode', 'Nama Akun', 'Saldo (IDR)'],
                    'rows' => $mapExcel($report['assets']),
                    'total_row' => ['Total Aset', '', $this->formatExcelDecimal($report['total_assets'])],
                ],
                [
                    'heading' => 'Kewajiban (Liabilities)',
                    'columns' => ['Kode', 'Nama Akun', 'Saldo (IDR)'],
                    'rows' => $mapExcel($report['liabilities']),
                    'total_row' => ['Total Kewajiban', '', $this->formatExcelDecimal($report['total_liabilities'])],
                ],
                [
                    'heading' => 'Ekuitas & Laba Berjalan (Equity)',
                    'columns' => ['Kode', 'Nama Akun', 'Saldo (IDR)'],
                    'rows' => $mapExcel($report['equity']),
                    'total_row' => ['Total Ekuitas', '', $this->formatExcelDecimal($report['total_equity'])],
                ],
            ],
            'excel_summary_rows' => [
                ['Total Aset (IDR)', '', $this->formatExcelDecimal($report['total_assets'])],
                ['Total Kewajiban + Ekuitas (IDR)', '', $this->formatExcelDecimal($report['total_liabilities_and_equity'])],
            ],
        ];
    }

    /**
     * Format Cash Flow Statement (Arus Kas) data for PDF and Excel export.
     *
     * @return array<string, mixed>
     */
    private function buildCashFlowDataset(Company $company, CarbonInterface $startDate, CarbonInterface $endDate): array
    {
        $report = $this->reportService->getCashFlowStatement((int) $company->getKey(), $startDate, $endDate);

        $mapPdf = fn (array $items): array => array_map(
            fn (array $row): array => [$row['code'], $row['name'], $this->formatRupiah($row['amount'])],
            $items,
        );
        $mapExcel = fn (array $items): array => array_map(
            fn (array $row): array => [$row['code'], $row['name'], $this->formatExcelDecimal($row['amount'])],
            $items,
        );

        return [
            'company_name' => $company->name,
            'report_title' => 'Laporan Arus Kas (Cash Flow Statement)',
            'file_slug' => 'arus-kas',
            'period_label' => 'Periode '.$startDate->format('d M Y').' s/d '.$endDate->format('d M Y'),
            'generated_at_label' => now()->format('d M Y H:i'),
            'status_badge_label' => $report['is_reconciled'] ? 'Terekonsiliasi' : 'Selisih Rekonsiliasi',
            'status_is_positive' => $report['is_reconciled'],
            'pdf_sections' => [
                [
                    'heading' => 'Aktivitas Operasi (Operating Activities)',
                    'columns' => ['Kode', 'Keterangan Akun', 'Arus Kas'],
                    'right_align_from' => 2,
                    'rows' => $mapPdf($report['operating']['items']),
                    'total_row' => ['Arus Kas Bersih Aktivitas Operasi', '', $this->formatRupiah($report['operating']['net_total'])],
                ],
                [
                    'heading' => 'Aktivitas Investasi (Investing Activities)',
                    'columns' => ['Kode', 'Keterangan Akun', 'Arus Kas'],
                    'right_align_from' => 2,
                    'rows' => $mapPdf($report['investing']['items']),
                    'total_row' => ['Arus Kas Bersih Aktivitas Investasi', '', $this->formatRupiah($report['investing']['net_total'])],
                ],
                [
                    'heading' => 'Aktivitas Pendanaan (Financing Activities)',
                    'columns' => ['Kode', 'Keterangan Akun', 'Arus Kas'],
                    'right_align_from' => 2,
                    'rows' => $mapPdf($report['financing']['items']),
                    'total_row' => ['Arus Kas Bersih Aktivitas Pendanaan', '', $this->formatRupiah($report['financing']['net_total'])],
                ],
            ],
            'pdf_summary_rows' => [
                ['label' => 'Saldo Kas Awal Periode', 'value' => $this->formatRupiah($report['opening_cash_balance'])],
                ['label' => 'Perubahan Kas Bersih (Net Cash Change)', 'value' => $this->formatRupiah($report['net_cash_change'])],
                ['label' => 'Saldo Kas Akhir Periode', 'value' => $this->formatRupiah($report['closing_cash_balance'])],
            ],
            'excel_sections' => [
                [
                    'heading' => 'Aktivitas Operasi (Operating Activities)',
                    'columns' => ['Kode', 'Keterangan Akun', 'Arus Kas (IDR)'],
                    'rows' => $mapExcel($report['operating']['items']),
                    'total_row' => ['Arus Kas Bersih Aktivitas Operasi', '', $this->formatExcelDecimal($report['operating']['net_total'])],
                ],
                [
                    'heading' => 'Aktivitas Investasi (Investing Activities)',
                    'columns' => ['Kode', 'Keterangan Akun', 'Arus Kas (IDR)'],
                    'rows' => $mapExcel($report['investing']['items']),
                    'total_row' => ['Arus Kas Bersih Aktivitas Investasi', '', $this->formatExcelDecimal($report['investing']['net_total'])],
                ],
                [
                    'heading' => 'Aktivitas Pendanaan (Financing Activities)',
                    'columns' => ['Kode', 'Keterangan Akun', 'Arus Kas (IDR)'],
                    'rows' => $mapExcel($report['financing']['items']),
                    'total_row' => ['Arus Kas Bersih Aktivitas Pendanaan', '', $this->formatExcelDecimal($report['financing']['net_total'])],
                ],
            ],
            'excel_summary_rows' => [
                ['Saldo Kas Awal Periode (IDR)', '', $this->formatExcelDecimal($report['opening_cash_balance'])],
                ['Perubahan Kas Bersih (IDR)', '', $this->formatExcelDecimal($report['net_cash_change'])],
                ['Saldo Kas Akhir Periode (IDR)', '', $this->formatExcelDecimal($report['closing_cash_balance'])],
            ],
        ];
    }

    /**
     * Resolve an active tenant Tag name strictly scoped to the given company.
     */
    private function resolveTagName(Company $company, ?int $tagId): ?string
    {
        if ($tagId === null || $tagId <= 0) {
            return null;
        }

        $name = Tag::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->whereKey($tagId)
            ->value('name');

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    /**
     * Format a bcmath decimal string as an Indonesian Rupiah display string without float conversion.
     */
    private function formatRupiah(string $amount): string
    {
        $trimmed = trim($amount);
        if (! preg_match('/^-?\d+(\.\d+)?$/', $trimmed)) {
            return 'Rp 0,00';
        }

        $isNegative = str_starts_with($trimmed, '-');
        $unsigned = $isNegative ? substr($trimmed, 1) : $trimmed;
        $rounded = bcadd($unsigned, '0.005', 2);
        [$intPart, $decPart] = explode('.', $rounded);
        $groupedInt = strrev(implode('.', str_split(strrev($intPart), 3)));
        $formatted = "Rp {$groupedInt},{$decPart}";

        return ($isNegative && bccomp($rounded, '0.00', 2) > 0) ? '-'.$formatted : $formatted;
    }

    /**
     * Format a bcmath decimal string to exact 2-decimal precision for Excel cells without float casts.
     */
    private function formatExcelDecimal(string $amount): string
    {
        $trimmed = trim($amount);
        if (! preg_match('/^-?\d+(\.\d+)?$/', $trimmed)) {
            return '0.00';
        }

        $isNegative = str_starts_with($trimmed, '-');
        $unsigned = $isNegative ? substr($trimmed, 1) : $trimmed;
        $rounded = bcadd($unsigned, '0.005', 2);

        return ($isNegative && bccomp($rounded, '0.00', 2) > 0) ? '-'.$rounded : $rounded;
    }
}

