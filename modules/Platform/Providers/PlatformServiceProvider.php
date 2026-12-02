<?php

declare(strict_types=1);

namespace Modules\Platform\Providers;

use App\Support\BaseModuleServiceProvider;
use Illuminate\Support\Facades\Event;
use Modules\Hris\Events\PayrollPaid;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Actions\UpdateCompanySettingsAction;
use Modules\Platform\Console\Commands\SendDueInvoiceRemindersCommand;
use Modules\Platform\Events\CompanyRegistered;
use Modules\Platform\Listeners\InitializeTenantPlatformDefaults;
use Modules\Platform\Listeners\SendLaundryReadyWhatsAppListener;
use Modules\Platform\Listeners\SendOrderPaidWhatsAppListener;
use Modules\Platform\Listeners\SendPayrollPaidWhatsAppListener;
use Modules\Platform\Services\CompanyModuleManagementService;
use Modules\Platform\Services\FonnteWhatsAppService;
use Modules\Platform\Services\PaymentGatewayResolver;
use Modules\Platform\Services\PlatformPaymentSettingService;
use Modules\Platform\Services\SaasLandingCatalogService;
use Modules\Platform\Services\SaasMidtransWebhookService;
use Modules\Platform\Services\SaasSubscriptionCheckoutService;
use Modules\Platform\Services\TenantModuleCatalogService;
use Modules\Transaction\Events\OrderPaid;
use Modules\Web\Events\LaundryOrderReady;

/**
 * Service provider for the Platform SaaS core domain module.
 */
class PlatformServiceProvider extends BaseModuleServiceProvider
{
    /**
     * Return the module directory name.
     */
    protected function moduleName(): string
    {
        return 'Platform';
    }

    /**
     * Register Platform services and actions in the service container.
     */
    public function register(): void
    {
        $this->app->singleton(PlatformPaymentSettingService::class);
        $this->app->singleton(PaymentGatewayResolver::class);
        $this->app->singleton(TenantModuleCatalogService::class);
        $this->app->singleton(CompanyModuleManagementService::class);
        $this->app->singleton(SaasLandingCatalogService::class);
        $this->app->singleton(SaasSubscriptionCheckoutService::class);
        $this->app->singleton(SaasMidtransWebhookService::class);
        $this->app->singleton(FonnteWhatsAppService::class);
        $this->app->singleton(ActivateCompanyModulesAction::class);
        $this->app->singleton(UpdateCompanySettingsAction::class);
    }

    /**
     * Bootstrap module assets, routes, listeners, and Artisan commands.
     */
    public function boot(): void
    {
        parent::boot();

        $this->commands([
            SendDueInvoiceRemindersCommand::class,
        ]);
    }

    /**
     * Subscribe Platform domain event listeners.
     */
    protected function bootListeners(): void
    {
        Event::listen(CompanyRegistered::class, InitializeTenantPlatformDefaults::class);
        Event::listen(OrderPaid::class, SendOrderPaidWhatsAppListener::class);
        Event::listen(LaundryOrderReady::class, SendLaundryReadyWhatsAppListener::class);
        Event::listen(PayrollPaid::class, SendPayrollPaidWhatsAppListener::class);
    }
}
