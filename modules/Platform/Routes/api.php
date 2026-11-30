<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Platform\Http\Controllers\SaasMidtransWebhookController;

/**
 * API webhook route for Platform Midtrans SaaS subscription settlements.
 */
Route::post('/v1/platform/webhooks/midtrans', SaasMidtransWebhookController::class)
    ->name('platform.webhooks.midtrans');

