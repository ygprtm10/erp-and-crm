<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function (): void {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/** Run daily generic recurring invoice generation across all active tenants without overlapping. */
Schedule::command('invoices:generate-recurring')
    ->dailyAt('07:00')
    ->withoutOverlapping();

/** Run daily cleanup synchronizing expired trial module flags for /backoffice statistics. */
Schedule::command('saas:expire-trials')
    ->dailyAt('00:15')
    ->withoutOverlapping();
