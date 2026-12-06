<?php

declare(strict_types=1);

namespace Modules\Transaction\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Modules\Platform\Enums\CompanyPermission;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\PurchaseBill;
use Modules\Transaction\Models\PurchaseOrder;
use Modules\Transaction\Models\SalesQuote;
use Modules\Transaction\Services\DocumentPrintService;

/**
 * Handles RBAC-protected tenant PDF/thermal receipt printing and privacy-safe public /pay invoice PDF downloads.
 */
class DocumentPrintController extends Controller
{
    /**
     * Inject DocumentPrintService for Zero-PHP document formatting and Dompdf rendering.
     */
    public function __construct(
        private readonly DocumentPrintService $printService,
    ) {}

    /**
     * Stream a Sales Invoice PDF for an authenticated tenant member holding ManageSalesBasic permission.
     */
    public function orderInvoicePdf(Request $request, Company $company, int $orderId): Response
    {
        $this->authorizeTenantPermissions($company, [CompanyPermission::ManageSalesBasic]);

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->find($orderId);

        abort_unless($order instanceof Order, 404);

        $data = $this->printService->buildOrderInvoiceData($order, $company, isPublic: false);
        $filename = $this->sanitizeFilename("invoice-{$order->order_number}.pdf");

        return $this->printService->renderPdfResponse(
            viewName: 'transaction::print.invoice-pdf',
            data: $data,
            filename: $filename,
            download: $request->boolean('download'),
        );
    }

    /**
     * Render a 58mm or 80mm thermal POS receipt view for staff holding ManageSalesBasic or AccessPos permission.
     */
    public function posReceipt(Request $request, Company $company, int $orderId): View
    {
        $this->authorizeTenantPermissions($company, [
            CompanyPermission::ManageSalesBasic,
            CompanyPermission::AccessPos,
        ]);

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->find($orderId);

        abort_unless($order instanceof Order, 404);

        $width = (int) $request->query('width', '80');
        $autoPrint = $request->boolean('autoprint');
        $data = $this->printService->buildPosReceiptData($order, $company, $width, $autoPrint);

        return view('transaction::print.pos-receipt', $data);
    }

    /**
     * Stream a Sales Quotation PDF for an authenticated tenant member holding ManageSalesAdvanced permission.
     */
    public function salesQuotePdf(Request $request, Company $company, int $salesQuoteId): Response
    {
        $this->authorizeTenantPermissions($company, [CompanyPermission::ManageSalesAdvanced]);

        $quote = SalesQuote::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->find($salesQuoteId);

        abort_unless($quote instanceof SalesQuote, 404);

        $data = $this->printService->buildSalesQuoteData($quote, $company);
        $filename = $this->sanitizeFilename("penawaran-{$quote->quote_number}.pdf");

        return $this->printService->renderPdfResponse(
            viewName: 'transaction::print.sales-quote-pdf',
            data: $data,
            filename: $filename,
            download: $request->boolean('download'),
        );
    }

    /**
     * Stream a Purchase Order PDF for an authenticated tenant member holding ManagePurchasing permission.
     */
    public function purchaseOrderPdf(Request $request, Company $company, int $purchaseOrderId): Response
    {
        $this->authorizeTenantPermissions($company, [CompanyPermission::ManagePurchasing]);

        $po = PurchaseOrder::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->find($purchaseOrderId);

        abort_unless($po instanceof PurchaseOrder, 404);

        $data = $this->printService->buildPurchaseOrderData($po, $company);
        $filename = $this->sanitizeFilename("po-{$po->po_number}.pdf");

        return $this->printService->renderPdfResponse(
            viewName: 'transaction::print.purchase-order-pdf',
            data: $data,
            filename: $filename,
            download: $request->boolean('download'),
        );
    }

    /**
     * Stream a Purchase Bill PDF for an authenticated tenant member holding ManagePurchasing permission.
     */
    public function purchaseBillPdf(Request $request, Company $company, int $purchaseBillId): Response
    {
        $this->authorizeTenantPermissions($company, [CompanyPermission::ManagePurchasing]);

        $bill = PurchaseBill::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->find($purchaseBillId);

        abort_unless($bill instanceof PurchaseBill, 404);

        $data = $this->printService->buildPurchaseBillData($bill, $company);
        $filename = $this->sanitizeFilename("tagihan-pembelian-{$bill->bill_number}.pdf");

        return $this->printService->renderPdfResponse(
            viewName: 'transaction::print.purchase-bill-pdf',
            data: $data,
            filename: $filename,
            download: $request->boolean('download'),
        );
    }

    /**
     * Stream a privacy-safe public Sales Invoice PDF from /pay/{companySlug}/{orderNumber}/pdf for guests.
     */
    public function publicOrderInvoicePdf(string $companySlug, string $orderNumber): Response
    {
        $company = Company::query()
            ->where('slug', trim($companySlug))
            ->where('is_active', true)
            ->first();

        abort_unless($company instanceof Company, 404);

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('order_number', trim($orderNumber))
            ->first();

        abort_unless($order instanceof Order, 404);

        $data = $this->printService->buildOrderInvoiceData($order, $company, isPublic: true);
        $filename = $this->sanitizeFilename("invoice-{$order->order_number}.pdf");

        return $this->printService->renderPdfResponse(
            viewName: 'transaction::print.invoice-pdf',
            data: $data,
            filename: $filename,
            download: true,
        );
    }

    /**
     * Verify tenant membership and that the user holds at least one of the required CompanyPermissions.
     *
     * @param  list<CompanyPermission>  $allowedPermissions
     */
    private function authorizeTenantPermissions(Company $company, array $allowedPermissions): void
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            abort(403);
        }

        if (! $user->is_super_admin && ! $user->canAccessTenant($company)) {
            abort(403);
        }

        foreach ($allowedPermissions as $permission) {
            if ($user->hasCompanyPermission($company, $permission)) {
                return;
            }
        }

        abort(403);
    }

    /**
     * Strip unsafe characters from downloadable PDF filenames.
     */
    private function sanitizeFilename(string $filename): string
    {
        return preg_replace('/[^A-Za-z0-9._-]/', '-', $filename) ?: 'document.pdf';
    }
}

