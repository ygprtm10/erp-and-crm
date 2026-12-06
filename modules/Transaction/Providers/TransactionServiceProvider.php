<?php

declare(strict_types=1);

namespace Modules\Transaction\Providers;

use App\Support\BaseModuleServiceProvider;
use Modules\Transaction\Console\Commands\GenerateRecurringInvoicesCommand;
use Modules\Transaction\Services\DocumentPrintService;
use Modules\Transaction\Services\MidtransPaymentGeneratorService;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Modules\Transaction\Services\PosShiftService;
use Modules\Transaction\Services\PublicOnlinePaymentUiService;
use Modules\Transaction\Services\PurchaseBillService;
use Modules\Transaction\Services\PurchaseOrderService;
use Modules\Transaction\Services\PurchaseReturnService;
use Modules\Transaction\Services\RecurringInvoiceService;
use Modules\Transaction\Services\SalesQuoteService;
use Modules\Transaction\Services\SalesReturnService;

/**
 * Service provider for the unified Transaction domain module.
 */
class TransactionServiceProvider extends BaseModuleServiceProvider
{
    /**
     * Return the module directory name.
     */
    protected function moduleName(): string
    {
        return 'Transaction';
    }

    /**
     * Register Transaction services in the container.
     */
    public function register(): void
    {
        $this->app->singleton(PosShiftService::class);
        $this->app->singleton(OrderCreationService::class);
        $this->app->singleton(OrderPaymentService::class);
        $this->app->singleton(MidtransPaymentGeneratorService::class);
        $this->app->singleton(PublicOnlinePaymentUiService::class);
        $this->app->singleton(SalesQuoteService::class);
        $this->app->singleton(RecurringInvoiceService::class);
        $this->app->singleton(PurchaseBillService::class);
        $this->app->singleton(PurchaseOrderService::class);
        $this->app->singleton(DocumentPrintService::class);
        $this->app->singleton(SalesReturnService::class);
        $this->app->singleton(PurchaseReturnService::class);
    }

    /**
     * Bootstrap Transaction migrations, views, routes, and Artisan console commands.
     */
    public function boot(): void
    {
        parent::boot();

        if ($this->app->runningInConsole()) {
            $this->commands([
                GenerateRecurringInvoicesCommand::class,
            ]);
        }
    }
}
