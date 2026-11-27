<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Web\Livewire\PublicLaundryTrackerPage;
use Modules\Web\Livewire\PublicQrOrderPage;
use Modules\Web\Livewire\PublicStorefrontPage;

/*
|--------------------------------------------------------------------------
| Web Module Public Routes
|--------------------------------------------------------------------------
| Exposes public tenant storefront, table QR self-ordering, and laundry
| tracking endpoints backed by Livewire 4 full-page components.
*/

Route::get('/s/{company:slug}', PublicStorefrontPage::class)->name('web.storefront');
Route::get('/qr/{qrToken}', PublicQrOrderPage::class)->name('web.qr-order');
Route::get('/track/{company:slug}/{orderNumber?}', PublicLaundryTrackerPage::class)->name('web.laundry.track');

