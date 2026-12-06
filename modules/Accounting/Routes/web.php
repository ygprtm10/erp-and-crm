<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Accounting\Http\Controllers\FinancialReportExportController;

/**
 * Authenticated, module-gated, RBAC-protected financial report PDF and Excel (.xlsx) export routes.
 */
Route::middleware(['auth'])
    ->prefix('app/{company:slug}/accounting/reports/export')
    ->group(function (): void {
        Route::get('/pdf', [FinancialReportExportController::class, 'exportPdf'])
            ->name('accounting.reports.export.pdf');

        Route::get('/excel', [FinancialReportExportController::class, 'exportExcel'])
            ->name('accounting.reports.export.excel');
    });

