<?php

declare(strict_types=1);

namespace Modules\Platform\Providers;

use App\Support\BaseModuleServiceProvider;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Actions\UpdateCompanySettingsAction;
use Modules\Platform\Console\Commands\ExpireCompanyTrialsCommand;
use Modules\Platform\Console\Commands\SendDueInvoiceRemindersCommand;
use Modules\Platform\Events\CompanyRegistered;
use Modules\Platform\Listeners\InitializeTenantPlatformDefaults;
use Modules\Platform\Listeners\SendOrderPaidWhatsAppListener;
use Modules\Platform\Services\CompanyModuleManagementService;
use Modules\Platform\Services\CompanyProvisioningService;
use Modules\Platform\Services\CompanyStaffService;
use Modules\Platform\Services\DashboardPreferenceService;
use Modules\Platform\Services\FonnteWhatsAppService;
use Modules\Platform\Services\LandingPageDataService;
use Modules\Platform\Services\PaymentGatewayResolver;
use Modules\Platform\Services\PlatformAuditLogService;
use Modules\Platform\Services\PlatformPaymentConfigService;
use Modules\Platform\Services\PlatformPaymentSettingService;
use Modules\Platform\Services\SaasCatalogPricingService;
use Modules\Platform\Services\SaasLandingCatalogService;
use Modules\Platform\Services\SaasMidtransWebhookService;
use Modules\Platform\Services\SaasPromoCodeService;
use Modules\Platform\Services\SaasRevenueAnalyticsService;
use Modules\Platform\Services\SaasSubscriptionCheckoutService;
use Modules\Platform\Services\SaasSubscriptionExportService;
use Modules\Platform\Services\TenantModuleCatalogService;
use Modules\Platform\View\Components\Landing\Footer;
use Modules\Platform\View\Components\Landing\Layout;
use Modules\Platform\View\Components\Landing\MediaSlot;
use Modules\Platform\View\Components\Landing\Navbar;
use Modules\Platform\View\Components\Landing\PromoAnnouncementBar;
use Modules\Transaction\Events\OrderPaid;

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
        $this->app->singleton(PlatformPaymentConfigService::class);
        $this->app->singleton(PaymentGatewayResolver::class);
        $this->app->singleton(SaasCatalogPricingService::class);
        $this->app->singleton(SaasPromoCodeService::class);
        $this->app->singleton(PlatformAuditLogService::class);
        $this->app->singleton(SaasRevenueAnalyticsService::class);
        $this->app->singleton(SaasSubscriptionExportService::class);
        $this->app->singleton(TenantModuleCatalogService::class);
        $this->app->singleton(CompanyModuleManagementService::class);
        $this->app->singleton(CompanyProvisioningService::class);
        $this->app->singleton(CompanyStaffService::class);
        $this->app->scoped(DashboardPreferenceService::class);
        $this->app->singleton(SaasLandingCatalogService::class);
        $this->app->singleton(LandingPageDataService::class);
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

        /** Register stateless public website Blade components using clean dot-notation tags. */
        Blade::component('landing.layout', Layout::class);
        Blade::component('landing.navbar', Navbar::class);
        Blade::component('landing.footer', Footer::class);
        Blade::component('landing.media-slot', MediaSlot::class);
        Blade::component('landing.promo-announcement-bar', PromoAnnouncementBar::class);

        $this->commands([
            SendDueInvoiceRemindersCommand::class,
            ExpireCompanyTrialsCommand::class,
        ]);
    }

    /**
     * Subscribe Platform domain event listeners.
     */
    protected function bootListeners(): void
    {
        Event::listen(CompanyRegistered::class, InitializeTenantPlatformDefaults::class);
        Event::listen(OrderPaid::class, SendOrderPaidWhatsAppListener::class);
    }
}
