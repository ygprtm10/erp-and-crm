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
use Modules\Hris\Enums\EmploymentStatus;
use Modules\Hris\Enums\PayrollRunStatus;
use Modules\Hris\Enums\PtkpStatus;
use Modules\Hris\Events\PayrollPaid;
use Modules\Hris\Models\Employee;
use Modules\Hris\Models\PayrollRun;
use Modules\Hris\Models\Payslip;
use Modules\Platform\Enums\WhatsAppEventType;
use Modules\Platform\Enums\WhatsAppLogStatus;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Models\WhatsAppNotificationLog;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Events\OrderPaid;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Modules\Web\Models\LaundryStageTemplate;
use Modules\Web\Services\LaundryOperationsService;
use Tests\TestCase;

/**
 * Feature tests verifying all 4 idempotent cross-module WhatsApp automation triggers via Fonnte.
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
     * Ensure OrderPaid triggers an idempotent WhatsApp receipt notification containing order details and track link.
     */
    public function test_order_paid_triggers_idempotent_whatsapp_receipt(): void
    {
        $this->seed(DatabaseSeeder::class);

        $kopiNusantara = Company::query()->where('slug', 'kopi-nusantara')->firstOrFail();
        $this->configureFonnteToken($kopiNusantara, 'fonnte-kopi-token');

        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $kopiNusantara->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $kopiNusantara->getKey())->where('sku', 'KFE-GAYO-250')->firstOrFail();

        $customer = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $kopiNusantara->getKey(),
            'code' => 'CUST-WA-01',
            'name' => 'Siti Pelanggan',
            'phone' => '0812-7777-8888',
            'is_customer' => true,
        ]);

        $order = app(OrderCreationService::class)->createOrder(
            company: $kopiNusantara,
            branch: $branch,
            channel: OrderChannel::Web,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '2.00']],
            contact: $customer,
        );

        /** Act 1: Pay order -> fires OrderPaid -> sends 1 WhatsApp receipt. */
        $payment = app(OrderPaymentService::class)->recordManualPayment($order, PaymentMethod::Cash, '170000.0000');

        /** Act 2: Re-dispatch OrderPaid -> idempotent check skips duplicate message. */
        OrderPaid::dispatch($order->fresh(['items.variant.product', 'payments', 'branch', 'company']), $payment);

        $logs = WhatsAppNotificationLog::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kopiNusantara->getKey())
            ->where('event_type', WhatsAppEventType::OrderPaid->value)
            ->get();

        $this->assertCount(1, $logs);
        $this->assertSame(WhatsAppLogStatus::Sent, $logs[0]->status);
        $this->assertSame('6281277778888', $logs[0]->recipient_phone);
        $this->assertStringContainsString($order->order_number, $logs[0]->message_body);
        $this->assertStringContainsString('Rp 170.000', $logs[0]->message_body);
        $this->assertStringContainsString('/track/kopi-nusantara/'.$order->order_number, $logs[0]->message_body);
    }

    /**
     * Ensure LaundryOperationsService dispatches LaundryOrderReady on final stage and notifies customer idempotently.
     */
    public function test_laundry_final_stage_triggers_idempotent_whatsapp_pickup_notice(): void
    {
        $this->seed(DatabaseSeeder::class);

        $kilatLaundry = Company::query()->where('slug', 'kilat-laundry')->firstOrFail();
        $this->configureFonnteToken($kilatLaundry, 'fonnte-laundry-token');

        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $kilatLaundry->getKey())->firstOrFail();
        $laundryVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $kilatLaundry->getKey())->where('sku', 'LND-CUCI-KOMPLIT')->firstOrFail();

        $customer = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $kilatLaundry->getKey(),
            'code' => 'CUST-LAUNDRY-WA',
            'name' => 'Budi Laundry',
            'phone' => '0813-4444-5555',
            'is_customer' => true,
        ]);

        $laundryService = app(LaundryOperationsService::class);
        $order = $laundryService->createLaundryOrder(
            company: $kilatLaundry,
            branchId: (int) $branch->getKey(),
            contactId: (int) $customer->getKey(),
            items: [['product_variant_id' => $laundryVariant->getKey(), 'qty' => '3.00']],
            estimatedReadyAt: now()->addDays(2),
        );

        /** Advance to intermediate stage -> should NOT send LaundryReady yet. */
        $laundryService->advanceLaundryStage($order, 'Dicuci', rackLocation: 'RAK-A1');

        $this->assertSame(0, WhatsAppNotificationLog::query()->withoutGlobalScope('company')->where('event_type', WhatsAppEventType::LaundryReady->value)->count());

        /** Advance to final stage template (is_final_stage = true) -> sends 1 LaundryReady message. */
        $finalStage = LaundryStageTemplate::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kilatLaundry->getKey())
            ->where('is_final_stage', true)
            ->firstOrFail();

        $laundryService->advanceLaundryStage($order->fresh(), $finalStage->name, rackLocation: 'RAK-B2');

        /** Re-advancing final stage stays idempotent without sending a second message. */
        $laundryService->advanceLaundryStage($order->fresh(), $finalStage->name, rackLocation: 'RAK-B2');

        $logs = WhatsAppNotificationLog::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kilatLaundry->getKey())
            ->where('event_type', WhatsAppEventType::LaundryReady->value)
            ->get();

        $this->assertCount(1, $logs);
        $this->assertSame(WhatsAppLogStatus::Sent, $logs[0]->status);
        $this->assertSame('6281344445555', $logs[0]->recipient_phone);
        $this->assertStringContainsString($order->order_number, $logs[0]->message_body);
        $this->assertStringContainsString('RAK-B2', $logs[0]->message_body);
        $this->assertStringContainsString('/track/kilat-laundry/'.$order->order_number, $logs[0]->message_body);
    }

    /**
     * Ensure PayrollPaid queues payslip WhatsApp summaries only for employees with phone numbers idempotently.
     */
    public function test_payroll_paid_triggers_idempotent_employee_payslip_notifications(): void
    {
        $this->seed(DatabaseSeeder::class);

        $sinergiKarya = Company::query()->where('slug', 'sinergi-karya')->firstOrFail();
        $this->configureFonnteToken($sinergiKarya, 'fonnte-hris-token');

        $employeeWithPhone = Employee::query()->withoutGlobalScope('company')->create([
            'company_id' => $sinergiKarya->getKey(),
            'employee_code' => 'EMP-WA-01',
            'full_name' => 'Andi Pratama',
            'phone' => '0817-1111-2222',
            'ptkp_status' => PtkpStatus::Tk0,
            'base_salary' => '5000000.0000',
            'employment_status' => EmploymentStatus::Active,
            'join_date' => '2026-01-01',
        ]);

        $employeeWithoutPhone = Employee::query()->withoutGlobalScope('company')->create([
            'company_id' => $sinergiKarya->getKey(),
            'employee_code' => 'EMP-WA-02',
            'full_name' => 'Tanpa Nomor',
            'phone' => null,
            'ptkp_status' => PtkpStatus::Tk0,
            'base_salary' => '4000000.0000',
            'employment_status' => EmploymentStatus::Active,
            'join_date' => '2026-01-01',
        ]);

        $payrollRun = PayrollRun::query()->withoutGlobalScope('company')->create([
            'company_id' => $sinergiKarya->getKey(),
            'payroll_number' => 'PAY-202611-WA',
            'period_month' => 11,
            'period_year' => 2026,
            'status' => PayrollRunStatus::Paid,
            'total_gross' => '9000000.0000',
            'total_net' => '8800000.0000',
            'paid_at' => now(),
        ]);

        Payslip::query()->withoutGlobalScope('company')->create([
            'company_id' => $sinergiKarya->getKey(),
            'payroll_run_id' => $payrollRun->getKey(),
            'employee_id' => $employeeWithPhone->getKey(),
            'base_salary' => '5000000.0000',
            'gross_salary' => '5000000.0000',
            'net_salary' => '4850000.0000',
        ]);

        Payslip::query()->withoutGlobalScope('company')->create([
            'company_id' => $sinergiKarya->getKey(),
            'payroll_run_id' => $payrollRun->getKey(),
            'employee_id' => $employeeWithoutPhone->getKey(),
            'base_salary' => '4000000.0000',
            'gross_salary' => '4000000.0000',
            'net_salary' => '3950000.0000',
        ]);

        /** Dispatch PayrollPaid twice and confirm only 1 log is sent for the employee with phone. */
        PayrollPaid::dispatch($payrollRun);
        PayrollPaid::dispatch($payrollRun);

        $logs = WhatsAppNotificationLog::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $sinergiKarya->getKey())
            ->where('event_type', WhatsAppEventType::PayrollPaid->value)
            ->get();

        $this->assertCount(1, $logs);
        $this->assertSame('6281711112222', $logs[0]->recipient_phone);
        $this->assertStringContainsString('11/2026', $logs[0]->message_body);
        $this->assertStringContainsString('Rp 4.850.000', $logs[0]->message_body);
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
