<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Platform\Http\Controllers\BackofficeSubscriptionExportController;
use Modules\Platform\Http\Controllers\KledoDashboardExportController;
use Modules\Platform\Http\Controllers\LandingPageController;
use Modules\Platform\Http\Controllers\PublicBlogController;
use Modules\Platform\Http\Controllers\PublicHelpCenterController;
use Modules\Platform\Http\Middleware\SetLandingLocale;

/**
 * Public multi-page Kledo-style SaaS website, SEO blog, and Help Center routes with bilingual locale middleware.
 */
Route::middleware([SetLandingLocale::class])->group(function (): void {
    Route::get('/', [LandingPageController::class, 'home'])
        ->name('platform.landing');

    Route::get('/fitur', [LandingPageController::class, 'features'])
        ->name('platform.features');

    Route::get('/solusi', [LandingPageController::class, 'solutions'])
        ->name('platform.solutions.index');

    Route::get('/solusi/{slug}', [LandingPageController::class, 'solutionDetail'])
        ->name('platform.solutions.show');

    Route::get('/harga', [LandingPageController::class, 'pricing'])
        ->name('platform.pricing');

    Route::get('/tentang', [LandingPageController::class, 'about'])
        ->name('platform.about');

    Route::get('/locale/{locale}', [LandingPageController::class, 'switchLocale'])
        ->whereIn('locale', ['id', 'en'])
        ->name('platform.locale.switch');

    /** Bilingual SEO Blog routes. */
    Route::get('/blog', [PublicBlogController::class, 'index'])
        ->name('platform.blog.index');

    Route::get('/blog/{slug}', [PublicBlogController::class, 'show'])
        ->name('platform.blog.show');

    /** Bilingual Help Center (Pusat Bantuan) routes. */
    Route::get('/bantuan', [PublicHelpCenterController::class, 'index'])
        ->name('platform.help.index');

    Route::get('/bantuan/{categorySlug}', [PublicHelpCenterController::class, 'category'])
        ->name('platform.help.category');

    Route::get('/bantuan/{categorySlug}/{articleSlug}', [PublicHelpCenterController::class, 'show'])
        ->name('platform.help.show');

    Route::post('/bantuan/{categorySlug}/{articleSlug}/feedback', [PublicHelpCenterController::class, 'feedback'])
        ->middleware('throttle:15,1')
        ->name('platform.help.feedback');
});

/**
 * Super Admin Backoffice financial report (.xlsx) and SUB-... PDF receipt download routes.
 */
Route::middleware(['auth'])->prefix('backoffice')->group(function (): void {
    Route::get('/exports/subscription-revenue', [BackofficeSubscriptionExportController::class, 'exportExcel'])
        ->name('platform.backoffice.subscriptions.export-excel');

    Route::get('/subscription-invoices/{subscriptionId}/receipt-pdf', [BackofficeSubscriptionExportController::class, 'downloadReceiptPdf'])
        ->whereNumber('subscriptionId')
        ->name('platform.backoffice.subscriptions.receipt-pdf');
});

/**
 * Authenticated, RBAC-protected tenant Kledo Dashboard PDF summary export route.
 */
Route::middleware(['auth'])
    ->prefix('app/{company:slug}/dashboard')
    ->group(function (): void {
        Route::get('/export-pdf', [KledoDashboardExportController::class, 'exportPdf'])
            ->name('platform.app.dashboard.export-pdf');
    });
