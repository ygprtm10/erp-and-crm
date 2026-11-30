<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Platform\Http\Controllers\SaasLandingController;

/**
 * Public web route for the main SaaS product landing page.
 */
Route::get('/', SaasLandingController::class)->name('platform.landing');

