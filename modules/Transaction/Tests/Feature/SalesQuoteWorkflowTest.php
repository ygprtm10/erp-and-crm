<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\StockMovement;
use Modules\Core\Models\Tag;
use Modules\Platform\Models\CompanySetting;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\SalesQuoteStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Models\SalesQuote;
use Modules\Transaction\Services\OrderPaymentService;
use Modules\Transaction\Services\SalesQuoteService;
use Tests\TestCase;

/**
 * Verifies non-posting Sales Quotations, atomic 1-click conversion into sales invoices, stock/journal isolation, /pay access, and tenant isolation.
 */
class SalesQuoteWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Filament panel and tenant context after each test.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);

        parent::tearDown();
    }

    /**
     * Ensure creating a SalesQuote never touches stock, journals, or payments, while convertToOrder creates a tagged invoice and blocks re-conversion.
     */
    public function test_sales_quote_is_non_posting_and_converts_atomically_to_order_with_tags_and_public_pay_link(): void
    {
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true, 'detail' => 'sent'], 200),
        ]);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $owner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $contact = Contact::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', 'PENGHUNI-101')->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'WRG-GALON-19L')->firstOrFail();
        $warungTag = Tag::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('slug', 'warung')->firstOrFail();

        $settings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->firstOrFail();
        $settings->update(['fonnte_token' => 'fonnte-demo-token-rusunawa']);

        $stockBefore = (string) InventoryStock::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('product_variant_id', $variant->getKey())
            ->value('quantity');
        $movementsBefore = StockMovement::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->count();
        $journalsBefore = Journal::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->count();
        $paymentsBefore = Payment::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->count();

        $quoteService = app(SalesQuoteService::class);

        /** Act 1: Create SalesQuote for 3x Air Galon @ Rp 21.000 minus Rp 3.000 discount = Rp 60.000. */
        $quote = $quoteService->createQuote(
            company: $rusunawa,
            branch: $branch,
            items: [
                ['product_variant_id' => (int) $variant->getKey(), 'quantity' => '3.00', 'unit_price' => '21000.0000'],
            ],
            contact: $contact,
            quoteDate: now(),
            validUntil: now()->addDays(10),
            discountAmount: '3000.0000',
            taxAmount: '0.0000',
            notes: 'Penawaran paket air galon bulanan',
            createdBy: $owner,
            tagIds: [(int) $warungTag->getKey()],
        );

        /** Assert non-posting invariants: ZERO stock change, ZERO journals, ZERO payments. */
        $this->assertSame(SalesQuoteStatus::Draft, $quote->status);
        $this->assertSame('63000.0000', $quote->subtotal);
        $this->assertSame('3000.0000', $quote->discount_amount);
        $this->assertSame('60000.0000', $quote->grand_total);
        $this->assertSame(
            $stockBefore,
            (string) InventoryStock::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('product_variant_id', $variant->getKey())->value('quantity'),
        );
        $this->assertSame($movementsBefore, StockMovement::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->count());
        $this->assertSame($journalsBefore, Journal::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->count());
        $this->assertSame($paymentsBefore, Payment::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->count());

        /** Act 2: Mark Sent and Convert Quote to Order with WhatsApp enabled. */
        $quoteService->markAsSent($quote);
        $this->assertSame(SalesQuoteStatus::Sent, $quote->refresh()->status);

        $dueDate = now()->addDays(7);
        $order = $quoteService->convertToOrder($quote, $owner, $dueDate, sendWhatsapp: true);

        $this->assertSame(OrderChannel::Invoice, $order->channel);
        $this->assertSame(PaymentStatus::Unpaid, $order->payment_status);
        $this->assertSame('63000.0000', $order->subtotal);
        $this->assertSame('3000.0000', $order->discount_total);
        $this->assertSame('60000.0000', $order->grand_total);
        $this->assertSame($dueDate->toDateString(), $order->due_date?->toDateString());
        $this->assertSame([$warungTag->getKey()], $order->tags()->withoutGlobalScope('company')->pluck('tags.id')->all());

        $quote->refresh();
        $this->assertSame(SalesQuoteStatus::Converted, $quote->status);
        $this->assertSame($order->getKey(), $quote->converted_order_id);

        /** Assert Fonnte WhatsApp request included official /pay/{slug}/{orderNumber} link. */
        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === 'https://api.fonnte.com/send'
            && str_contains((string) $req['message'], "/pay/rusunawa-sejahtera/{$order->order_number}"));

        /** Assert guest public /pay page for converted Order returns 200 OK. */
        $this->get("/pay/rusunawa-sejahtera/{$order->order_number}")
            ->assertOk()
            ->assertSee($order->order_number);

        /** Assert settling the converted order deducts inventory stock and posts a tagged Journal. */
        $cashAccount = Account::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('code', '1101')->firstOrFail();
        app(OrderPaymentService::class)->recordManualPayment($order, \Modules\Transaction\Enums\PaymentMethod::Cash, (string) $order->grand_total, $cashAccount, $owner);

        $stockAfter = (string) InventoryStock::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('product_variant_id', $variant->getKey())->value('quantity');
        $this->assertSame(0, bccomp(bcsub($stockBefore, '3.00', 2), $stockAfter, 2));

        $orderJournal = Journal::query()->withoutGlobalScope('company')->where('reference_type', Order::class)->where('reference_id', $order->getKey())->firstOrFail();
        $this->assertSame([$warungTag->getKey()], $orderJournal->tags()->withoutGlobalScope('company')->pluck('tags.id')->all());

        /** Assert second conversion attempt is rejected cleanly. */
        $this->expectException(DomainException::class);
        $quoteService->convertToOrder($quote, $owner);
    }

    /**
     * Ensure SalesQuoteResource routes return 200 for Rusunawa Sejahtera & CV Mandiri Jasa and enforce cross-tenant isolation.
     */
    public function test_sales_quote_filament_routes_accessible_and_tenant_isolated(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $jasaOwner = User::query()->where('email', 'jasa@test.com')->firstOrFail();
        $rusunawaQuote = SalesQuote::query()->withoutGlobalScope('company')->where('quote_number', 'QUO-RSN-001')->firstOrFail();
        $jasaQuote = SalesQuote::query()->withoutGlobalScope('company')->where('quote_number', 'QUO-JASA-001')->firstOrFail();

        $this->actingAs($rusunawaOwner)
            ->get('/app/rusunawa-sejahtera/sales-quotes')
            ->assertOk()
            ->assertSee('QUO-RSN-001')
            ->assertDontSee('QUO-JASA-001');

        $this->actingAs($rusunawaOwner)
            ->get('/app/rusunawa-sejahtera/sales-quotes/create')
            ->assertOk();

        $this->actingAs($rusunawaOwner)
            ->get('/app/rusunawa-sejahtera/sales-quotes/'.$rusunawaQuote->getKey())
            ->assertOk()
            ->assertSee('QUO-RSN-001');

        /** Cross-tenant access to CV Mandiri Jasa's quote from Rusunawa Sejahtera must return 404. */
        $this->actingAs($rusunawaOwner)
            ->get('/app/rusunawa-sejahtera/sales-quotes/'.$jasaQuote->getKey())
            ->assertNotFound();

        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);

        $this->actingAs($jasaOwner)
            ->get('/app/cv-mandiri-jasa/sales-quotes')
            ->assertOk()
            ->assertSee('QUO-JASA-001');
    }
}

