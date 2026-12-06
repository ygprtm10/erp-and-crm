<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Transaction\Http\Controllers\DocumentPrintController;

/**
 * Authenticated tenant-scoped PDF and thermal POS receipt printing routes.
 */
Route::middleware(['auth'])
    ->prefix('app/{company:slug}/print')
    ->group(function (): void {
        Route::get('/orders/{orderId}/pdf', [DocumentPrintController::class, 'orderInvoicePdf'])
            ->whereNumber('orderId')
            ->name('transaction.print.order-pdf');

        Route::get('/orders/{orderId}/receipt', [DocumentPrintController::class, 'posReceipt'])
            ->whereNumber('orderId')
            ->name('transaction.print.pos-receipt');

        Route::get('/sales-quotes/{salesQuoteId}/pdf', [DocumentPrintController::class, 'salesQuotePdf'])
            ->whereNumber('salesQuoteId')
            ->name('transaction.print.sales-quote-pdf');

        Route::get('/purchase-orders/{purchaseOrderId}/pdf', [DocumentPrintController::class, 'purchaseOrderPdf'])
            ->whereNumber('purchaseOrderId')
            ->name('transaction.print.purchase-order-pdf');

        Route::get('/purchase-bills/{purchaseBillId}/pdf', [DocumentPrintController::class, 'purchaseBillPdf'])
            ->whereNumber('purchaseBillId')
            ->name('transaction.print.purchase-bill-pdf');
    });

/**
 * Guest-accessible privacy-safe Sales Invoice PDF download route for /pay portal.
 */
Route::get('/pay/{companySlug}/{orderNumber}/pdf', [DocumentPrintController::class, 'publicOrderInvoicePdf'])
    ->name('transaction.public.order-pdf');

