<?php

declare(strict_types=1);

namespace Modules\Web\Providers;

use App\Support\BaseModuleServiceProvider;
use Modules\Web\Services\KitchenDisplayService;
use Modules\Web\Services\LaundryOperationsService;
use Modules\Web\Services\PublicStorefrontService;
use Modules\Web\Services\QrOrderService;

/**
 * Service provider for the Web storefront, QR self-order KDS, and Laundry tracking module.
 */
class WebServiceProvider extends BaseModuleServiceProvider
{
    /**
     * Return the module directory name.
     */
    protected function moduleName(): string
    {
        return 'Web';
    }

    /**
     * Register Web, QR Order, KDS, and Laundry domain services in the container.
     */
    public function register(): void
    {
        $this->app->singleton(PublicStorefrontService::class);
        $this->app->singleton(QrOrderService::class);
        $this->app->singleton(KitchenDisplayService::class);
        $this->app->singleton(LaundryOperationsService::class);
    }
}

