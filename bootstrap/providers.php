<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\AppPanelProvider;
use App\Providers\Filament\PayPanelProvider;
use App\Providers\Filament\PosPanelProvider;
use Modules\Accounting\Providers\AccountingServiceProvider;
use Modules\Core\Providers\CoreServiceProvider;
use Modules\Platform\Providers\PlatformServiceProvider;
use Modules\Transaction\Providers\TransactionServiceProvider;

return [
    AppServiceProvider::class,
    AdminPanelProvider::class,
    AppPanelProvider::class,
    PayPanelProvider::class,
    PosPanelProvider::class,

    /** Fundamental Kledo-aligned SaaS accounting, billing, inventory, and POS modules. */
    PlatformServiceProvider::class,
    CoreServiceProvider::class,
    AccountingServiceProvider::class,
    TransactionServiceProvider::class,
];
