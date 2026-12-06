<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\PurchaseBill;
use Modules\Transaction\Models\PurchaseOrder;
use Modules\Transaction\Models\SalesQuote;
use Tests\TestCase;

/**
 * Verifies PDF document downloads, thermal POS receipts (58mm/80mm), public /pay PDF downloads, RBAC, and tenant isolation.
 */
class DocumentPrintAndReceiptTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure authorized roles download valid PDF streams (%PDF-) and unauthorized roles or cross-tenant requests are rejected.
     */
    public function test_business_document_pdfs_enforce_rbac_and_tenant_isolation(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $financeAdmin = User::query()->where('email', 'keuangan.rusunawa@test.com')->firstOrFail();
        $warehouse = User::query()->where('email', 'gudang.rusunawa@test.com')->firstOrFail();
        $cashier = User::query()->where('email', 'kasir.rusunawa@test.com')->firstOrFail();
        $otherTenantOwner = User::query()->where('email', 'owner@test.com')->firstOrFail();

        $order = Order::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('order_number', 'INV-RSN-001')->firstOrFail();
        $quote = SalesQuote::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('quote_number', 'QUO-RSN-001')->firstOrFail();
        $po = PurchaseOrder::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('po_number', 'PO-RSN-001')->firstOrFail();
        $bill = PurchaseBill::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('bill_number', 'BILL-RSN-001')->firstOrFail();
        $otherOrder = Order::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();

        $orderPdfUrl = route('transaction.print.order-pdf', ['company' => $rusunawa->slug, 'orderId' => $order->getKey()]);
        $quotePdfUrl = route('transaction.print.sales-quote-pdf', ['company' => $rusunawa->slug, 'salesQuoteId' => $quote->getKey()]);
        $poPdfUrl = route('transaction.print.purchase-order-pdf', ['company' => $rusunawa->slug, 'purchaseOrderId' => $po->getKey()]);
        $billPdfUrl = route('transaction.print.purchase-bill-pdf', ['company' => $rusunawa->slug, 'purchaseBillId' => $bill->getKey()]);

        /** Owner and FinanceAdmin can download all 4 PDF document types. */
        foreach ([$owner, $financeAdmin] as $privilegedUser) {
            foreach ([$orderPdfUrl, $quotePdfUrl, $poPdfUrl, $billPdfUrl] as $url) {
                $response = $this->actingAs($privilegedUser)->get($url);
                $response->assertOk();
                $response->assertHeader('content-type', 'application/pdf');
                $this->assertStringStartsWith('%PDF-', (string) $response->getContent());
            }
        }

        /** Cashier can print Sales Invoice PDF, but receives 403 Forbidden on Quotation, PO, and Purchase Bill PDFs. */
        $cashierInvoice = $this->actingAs($cashier)->get($orderPdfUrl);
        $cashierInvoice->assertOk();
        $cashierInvoice->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', (string) $cashierInvoice->getContent());

        $this->actingAs($cashier)->get($quotePdfUrl)->assertForbidden();
        $this->actingAs($cashier)->get($poPdfUrl)->assertForbidden();
        $this->actingAs($cashier)->get($billPdfUrl)->assertForbidden();

        /** WarehouseStaff can print PO and Purchase Bill PDFs, but receives 403 Forbidden on Sales Invoice and Quotation PDFs. */
        foreach ([$poPdfUrl, $billPdfUrl] as $url) {
            $resp = $this->actingAs($warehouse)->get($url);
            $resp->assertOk();
            $resp->assertHeader('content-type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-', (string) $resp->getContent());
        }
        $this->actingAs($warehouse)->get($orderPdfUrl)->assertForbidden();
        $this->actingAs($warehouse)->get($quotePdfUrl)->assertForbidden();

        /** Cross-tenant access: Toko Maju owner requesting Rusunawa route -> 403; Rusunawa owner requesting Toko Maju order ID -> 404. */
        $this->actingAs($otherTenantOwner)->get($orderPdfUrl)->assertForbidden();
        $this->actingAs($owner)
            ->get(route('transaction.print.order-pdf', ['company' => $rusunawa->slug, 'orderId' => $otherOrder->getKey()]))
            ->assertNotFound();
    }

    /**
     * Ensure unauthenticated guests can download a privacy-safe Sales Invoice PDF from /pay/{companySlug}/{orderNumber}/pdf.
     */
    public function test_guest_can_download_public_invoice_pdf_from_pay_portal(): void
    {
        $this->seed(DatabaseSeeder::class);

        $response = $this->get('/pay/rusunawa-sejahtera/INV-RSN-001/pdf');
        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', (string) $response->getContent());

        /** Invalid order number or mismatched tenant slug must return 404. */
        $this->get('/pay/toko-maju/INV-RSN-001/pdf')->assertNotFound();
        $this->get('/pay/rusunawa-sejahtera/NON-EXISTENT/pdf')->assertNotFound();
    }

    /**
     * Ensure POS thermal receipt renders 58mm and 80mm layouts for Owner & Cashier while denying WarehouseStaff (403).
     */
    public function test_pos_thermal_receipt_supports_58mm_and_80mm_with_rbac(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $cashier = User::query()->where('email', 'kasir.rusunawa@test.com')->firstOrFail();
        $warehouse = User::query()->where('email', 'gudang.rusunawa@test.com')->firstOrFail();

        $posOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->where('order_number', 'POS-RSN-001')
            ->firstOrFail();

        $url58 = route('transaction.print.pos-receipt', [
            'company' => $rusunawa->slug,
            'orderId' => $posOrder->getKey(),
            'width' => 58,
        ]);
        $url80 = route('transaction.print.pos-receipt', [
            'company' => $rusunawa->slug,
            'orderId' => $posOrder->getKey(),
            'width' => 80,
        ]);

        foreach ([$owner, $cashier] as $allowedUser) {
            $this->actingAs($allowedUser)
                ->get($url58)
                ->assertOk()
                ->assertSee('receipt-58')
                ->assertSee('POS-RSN-001')
                ->assertSee('Cetak Struk');

            $this->actingAs($allowedUser)
                ->get($url80)
                ->assertOk()
                ->assertSee('receipt-80')
                ->assertSee('POS-RSN-001');
        }

        /** WarehouseStaff lacks both ManageSalesBasic and AccessPos -> 403 Forbidden. */
        $this->actingAs($warehouse)->get($url80)->assertForbidden();
    }
}

