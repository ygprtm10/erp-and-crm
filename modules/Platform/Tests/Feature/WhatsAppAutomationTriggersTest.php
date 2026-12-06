<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Platform\Enums\WhatsAppEventType;
use Modules\Platform\Enums\WhatsAppLogStatus;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Models\WhatsAppNotificationLog;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Events\OrderPaid;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Tests\TestCase;

/**
 * Feature tests verifying idempotent Kledo-aligned WhatsApp automation triggers via Fonnte (OrderPaid & Due Reminders).
 */
class WhatsAppAutomationTriggersTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Configure fake Fonnte HTTP responses before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            'https://api.fonnte.com/send' => Http::response([
                'status' => true,
                'detail' => 'success! message in queue',
            ], 200),
        ]);
    }

    /**
     * Ensure OrderPaid triggers an idempotent WhatsApp receipt notification containing invoice details.
     */
    public function test_order_paid_triggers_idempotent_whatsapp_receipt(): void
    {
        $this->seed(DatabaseSeeder::class);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $this->configureFonnteToken($rusunawa, 'fonnte-rusunawa-token');

        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'LND-KILOAN')->firstOrFail();

        $customer = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $rusunawa->getKey(),
            'code' => 'CUST-WA-01',
            'name' => 'Siti Pelanggan',
            'phone' => '0812-7777-8888',
            'is_customer' => true,
        ]);

        $order = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $branch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '5.00']],
            contact: $customer,
        );

        /** Act 1: Pay order -> fires OrderPaid -> sends 1 WhatsApp receipt. */
        $payment = app(OrderPaymentService::class)->recordManualPayment($order, PaymentMethod::Cash, '40000.0000');

        /** Act 2: Re-dispatch OrderPaid -> idempotent check skips duplicate message. */
        OrderPaid::dispatch($order->fresh(['items.variant.product', 'payments', 'branch', 'company']), $payment);

        $logs = WhatsAppNotificationLog::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->where('event_type', WhatsAppEventType::OrderPaid->value)
            ->get();

        $this->assertCount(1, $logs);
        $this->assertSame(WhatsAppLogStatus::Sent, $logs[0]->status);
        $this->assertSame('6281277778888', $logs[0]->recipient_phone);
        $this->assertStringContainsString($order->order_number, $logs[0]->message_body);
        $this->assertStringContainsString('Rp 40.000', $logs[0]->message_body);
    }

    /**
     * Ensure notifications:send-due-reminders sends daily idempotent reminders only for unpaid/partial orders due today/tomorrow.
     */
    public function test_due_invoice_reminders_command_sends_daily_idempotent_reminders(): void
    {
        $this->seed(DatabaseSeeder::class);

        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $this->configureFonnteToken($tokoMaju, 'fonnte-due-token');

        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('sku', 'KOPI-ARB-250')->firstOrFail();

        $customer = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'code' => 'CUST-DUE-WA',
            'name' => 'PT Mitra Invoice',
            'phone' => '0818-9999-0000',
            'is_customer' => true,
        ]);

        $orderService = app(OrderCreationService::class);

        $dueTodayOrder = $orderService->createOrder(
            company: $tokoMaju,
            branch: $branch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1.00']],
            contact: $customer,
            orderNumber: 'TRX-DUE-TODAY',
            dueDate: now(),
        );

        $dueTomorrowPartial = $orderService->createOrder(
            company: $tokoMaju,
            branch: $branch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '2.00']],
            contact: $customer,
            orderNumber: 'TRX-DUE-TOMORROW',
            dueDate: now()->addDay(),
        );
        $dueTomorrowPartial->update(['payment_status' => PaymentStatus::Partial]);

        /** Future due date (+5 days) and already-paid order must NOT receive reminders. */
        $orderService->createOrder(
            company: $tokoMaju,
            branch: $branch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1.00']],
            contact: $customer,
            orderNumber: 'TRX-DUE-LATER',
            dueDate: now()->addDays(5),
        );

        $paidDueOrder = $orderService->createOrder(
            company: $tokoMaju,
            branch: $branch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1.00']],
            contact: $customer,
            orderNumber: 'TRX-DUE-PAID',
            dueDate: now(),
        );
        $paidDueOrder->update(['payment_status' => PaymentStatus::Paid]);

        /** Run command twice consecutively and verify exactly 2 reminders sent on day 1 (idempotent). */
        $this->artisan('notifications:send-due-reminders', ['--company_id' => $tokoMaju->getKey()])->assertSuccessful();
        $this->artisan('notifications:send-due-reminders', ['--company_id' => $tokoMaju->getKey()])->assertSuccessful();

        $logs = WhatsAppNotificationLog::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('event_type', WhatsAppEventType::InvoiceDueReminder->value)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $logs);
        $this->assertEqualsCanonicalizing(
            [$dueTodayOrder->getKey(), $dueTomorrowPartial->getKey()],
            $logs->pluck('reference_id')->all(),
        );
    }

    /**
     * Helper setting encrypted Fonnte API token on the target company settings row.
     */
    private function configureFonnteToken(Company $company, string $token): void
    {
        $settings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->firstOrFail();

        $settings->update(['fonnte_token' => $token]);
    }
}
