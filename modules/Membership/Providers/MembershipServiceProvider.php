<?php

declare(strict_types=1);

namespace Modules\Membership\Providers;

use App\Support\BaseModuleServiceProvider;
use Illuminate\Support\Facades\Event;
use Modules\Membership\Console\Commands\ExpireSubscriptionsCommand;
use Modules\Membership\Console\Commands\GenerateMembershipRenewalInvoicesCommand;
use Modules\Membership\Listeners\ActivateMembershipOnOrderPaidListener;
use Modules\Membership\Services\MembershipBillingService;
use Modules\Membership\Services\MembershipCheckInService;
use Modules\Membership\Services\MembershipFreezeService;
use Modules\Membership\Services\MembershipSubscriptionService;
use Modules\Transaction\Events\OrderPaid;

/**
 * Service provider for the Membership, gym subscription, freeze, and check-in module.
 */
class MembershipServiceProvider extends BaseModuleServiceProvider
{
    /**
     * Return the module directory name.
     */
    protected function moduleName(): string
    {
        return 'Membership';
    }

    /**
     * Register Membership domain services in the service container.
     */
    public function register(): void
    {
        $this->app->singleton(MembershipSubscriptionService::class);
        $this->app->singleton(MembershipBillingService::class);
        $this->app->singleton(MembershipFreezeService::class);
        $this->app->singleton(MembershipCheckInService::class);
    }

    /**
     * Bootstrap module migrations, views, routes, event listeners, and Artisan commands.
     */
    public function boot(): void
    {
        parent::boot();

        $this->commands([
            ExpireSubscriptionsCommand::class,
            GenerateMembershipRenewalInvoicesCommand::class,
        ]);
    }

    /**
     * Subscribe Membership listeners to cross-module Transaction events.
     */
    protected function bootListeners(): void
    {
        Event::listen(OrderPaid::class, ActivateMembershipOnOrderPaidListener::class);
    }
}

