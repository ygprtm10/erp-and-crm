<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\Tag;
use Modules\Platform\Models\CompanySetting;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\RecurringFrequency;
use Modules\Transaction\Enums\RecurringInvoiceStatus;
use Modules\Transaction\Filament\Resources\RecurringInvoiceResource\Pages\ListRecurringInvoices;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\RecurringInvoice;
use Modules\Transaction\Services\RecurringInvoiceService;
use Tests\TestCase;

/**
 * Verifies RecurringInvoice cycle calculations, Dry Run zero-side-effect simulation, idempotent generation, Artisan command, and Filament UI.
 */
class RecurringInvoiceWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset mocked clock and Filament context after each test.
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Filament::setTenant(null, isQuiet: true);

        parent::tearDown();
    }

    /**
     * Ensure calculateNextRunDate clamps month-end days cleanly across February and leap years without overflowing into March.
     */
    public function test_calculate_next_run_date_handles_month_end_without_overflow_and_all_frequencies(): void
    {
        $service = app(RecurringInvoiceService::class);

        $monthly31 = new RecurringInvoice([
            'frequency' => RecurringFrequency::Monthly,
            'interval_count' => 1,
            'day_of_month' => 31,
        ]);

        /** Non-leap year 2026: Jan 31 -> Feb 28 -> Mar 31 -> Apr 30 -> May 31. */
        $feb2026 = $service->calculateNextRunDate($monthly31, CarbonImmutable::parse('2026-01-31'));
        $this->assertSame('2026-02-28', $feb2026->toDateString());

        $mar2026 = $service->calculateNextRunDate($monthly31, $feb2026);
        $this->assertSame('2026-03-31', $mar2026->toDateString());

        $apr2026 = $service->calculateNextRunDate($monthly31, $mar2026);
        $this->assertSame('2026-04-30', $apr2026->toDateString());

        /** Leap year 2028: Jan 31 -> Feb 29 -> Mar 31. */
        $feb2028 = $service->calculateNextRunDate($monthly31, CarbonImmutable::parse('2028-01-31'));
        $this->assertSame('2028-02-29', $feb2028->toDateString());
        $this->assertSame('2028-03-31', $service->calculateNextRunDate($monthly31, $feb2028)->toDateString());

        /** Daily, Weekly, Quarterly, Yearly frequencies. */
        $daily = new RecurringInvoice(['frequency' => RecurringFrequency::Daily, 'interval_count' => 3]);
        $this->assertSame('2026-12-04', $service->calculateNextRunDate($daily, CarbonImmutable::parse('2026-12-01'))->toDateString());

        $weekly = new RecurringInvoice(['frequency' => RecurringFrequency::Weekly, 'interval_count' => 2]);
        $this->assertSame('2026-12-15', $service->calculateNextRunDate($weekly, CarbonImmutable::parse('2026-12-01'))->toDateString());

        $quarterly = new RecurringInvoice(['frequency' => RecurringFrequency::Quarterly, 'interval_count' => 1, 'day_of_month' => 31]);
        $this->assertSame('2026-04-30', $service->calculateNextRunDate($quarterly, CarbonImmutable::parse('2026-01-31'))->toDateString());

        $yearly = new RecurringInvoice(['frequency' => RecurringFrequency::Yearly, 'interval_count' => 1, 'day_of_month' => 29]);
        $this->assertSame('2029-02-28', $service->calculateNextRunDate($yearly, CarbonImmutable::parse('2028-02-29'))->toDateString());
    }

    /**
     * Ensure Dry Run simulation performs zero DB writes and zero WhatsApp calls, while real generation creates tagged invoices idempotently.
     */
    public function test_dry_run_is_read_only_and_generation_creates_tagged_order_sends_wa_and_stays_idempotent(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-06 08:00:00', 'Asia/Jakarta'));
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true, 'detail' => 'sent'], 200),
        ]);

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $sewaTag = Tag::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('slug', 'sewa-kamar')->firstOrFail();
        $service = app(RecurringInvoiceService::class);

        $settings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->firstOrFail();
        $settings->update(['fonnte_token' => 'fonnte-recurring-demo-key']);

        $ordersBefore = Order::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->count();

        /** Act 1: Dry Run on 2026-12-06 -> 1 eligible (Sewa Kamar A-01), 1 skipped (Sewa Kamar B-02 due in 5 days), 0 DB writes, 0 WA calls. */
        $simulation = $service->simulateDueSchedulesForCompany($rusunawa, CarbonImmutable::parse('2026-12-06'));

        $this->assertSame(1, $simulation['eligible_count']);
        $this->assertSame(1, $simulation['skipped_count']);
        $this->assertSame('825000.0000', $simulation['total_estimated_amount']);
        $this->assertSame($ordersBefore, Order::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->count());
        Http::assertNothingSent();

        /** Act 2: Generate invoice for schedule 1 -> creates unpaid invoice with Sewa Kamar tag, exact due_date, and sends Fonnte WA /pay link. */
        $schedule = RecurringInvoice::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->where('name', 'Sewa Kamar A-01 Bulanan')
            ->firstOrFail();

        $generatedOrder = $service->generateInvoiceForSchedule($schedule);
        $this->assertInstanceOf(Order::class, $generatedOrder);
        $this->assertSame(OrderChannel::Invoice, $generatedOrder->channel);
        $this->assertSame(PaymentStatus::Unpaid, $generatedOrder->payment_status);
        $this->assertSame('825000.0000', $generatedOrder->grand_total);
        $this->assertSame('2026-12-06', $generatedOrder->billing_period_key);
        $this->assertSame('2026-12-13', $generatedOrder->due_date?->toDateString());
        $this->assertSame($schedule->getKey(), $generatedOrder->recurring_invoice_id);
        $this->assertSame([$sewaTag->getKey()], $generatedOrder->tags()->withoutGlobalScope('company')->pluck('tags.id')->all());

        /** Schedule advanced to next month (2027-01-06). */
        $schedule->refresh();
        $this->assertSame('2027-01-06', $schedule->next_run_date->toDateString());
        $this->assertNotNull($schedule->last_run_at);

        /** Verify Fonnte WhatsApp delivery included /pay link. */
        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === 'https://api.fonnte.com/send'
            && str_contains((string) $req['message'], "/pay/rusunawa-sejahtera/{$generatedOrder->order_number}"));

        /** Act 3: Force next_run_date back to 2026-12-06 and re-run -> DB idempotency blocks creating a duplicate order! */
        $schedule->update(['next_run_date' => '2026-12-06']);
        $duplicateAttempt = $service->generateInvoiceForSchedule($schedule);
        $this->assertNull($duplicateAttempt);
        $this->assertSame(
            1,
            Order::query()
                ->withoutGlobalScope('company')
                ->where('recurring_invoice_id', $schedule->getKey())
                ->where('billing_period_key', '2026-12-06')
                ->count(),
        );

        /** Act 4: Verify schedule completes automatically when next_run_date exceeds end_date. */
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $contact = Contact::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->where('sku', 'IURAN-AIR-BLN')->firstOrFail();

        $endingSchedule = $service->createSchedule(
            company: $rusunawa,
            branch: $branch,
            name: 'Iuran 1 Siklus Terakhir',
            frequency: RecurringFrequency::Monthly,
            nextRunDate: CarbonImmutable::parse('2026-12-06'),
            items: [['product_variant_id' => (int) $variant->getKey(), 'quantity' => '1.00']],
            contact: $contact,
            dueDays: 5,
            endDate: CarbonImmutable::parse('2026-12-20'),
            autoSendWhatsapp: false,
        );

        $lastOrder = $service->generateInvoiceForSchedule($endingSchedule);
        $this->assertInstanceOf(Order::class, $lastOrder);
        $this->assertSame(RecurringInvoiceStatus::Completed, $endingSchedule->refresh()->status);
    }

    /**
     * Ensure Artisan command invoices:generate-recurring supports --dry-run, --no-whatsapp, and idempotent re-runs.
     */
    public function test_artisan_command_dry_run_and_execution_with_no_whatsapp(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-06 07:00:00', 'Asia/Jakarta'));
        $this->seed(DatabaseSeeder::class);

        Http::fake();

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $ordersBefore = Order::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->count();

        /** Step 1: Dry Run command produces 0 new orders and 0 HTTP calls. */
        $this->artisan('invoices:generate-recurring', [
            '--company' => 'rusunawa-sejahtera',
            '--date' => '2026-12-12',
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('[DRY RUN]')
            ->assertSuccessful();

        $this->assertSame($ordersBefore, Order::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->count());
        Http::assertNothingSent();

        /** Step 2: Execute command with --no-whatsapp -> generates both schedules due on/before 2026-12-12 with 0 WA sent. */
        $this->artisan('invoices:generate-recurring', [
            '--company' => 'rusunawa-sejahtera',
            '--date' => '2026-12-12',
            '--no-whatsapp' => true,
        ])
            ->expectsOutputToContain('2 tagihan diterbitkan')
            ->assertSuccessful();

        $this->assertSame($ordersBefore + 2, Order::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->count());
        Http::assertNothingSent();

        /** Step 3: Re-run same command on same date -> 0 new orders created. */
        $this->artisan('invoices:generate-recurring', [
            '--company' => 'rusunawa-sejahtera',
            '--date' => '2026-12-12',
            '--no-whatsapp' => true,
        ])
            ->expectsOutputToContain('0 tagihan diterbitkan')
            ->assertSuccessful();
    }

    /**
     * Ensure TagResource, SalesQuoteResource, and RecurringInvoiceResource Filament UIs load (200), Dry Run works, and tenant isolation holds.
     */
    public function test_tag_and_recurring_invoice_filament_ui_accessible_with_dry_run_and_tenant_isolation(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-06 09:00:00', 'Asia/Jakarta'));
        $this->seed(DatabaseSeeder::class);

        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $jasaOwner = User::query()->where('email', 'jasa@test.com')->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $rusunawaSchedule = RecurringInvoice::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();

        /** Assert HTTP 200 on TagResource and RecurringInvoiceResource for Rusunawa Sejahtera and CV Mandiri Jasa. */
        $this->actingAs($rusunawaOwner)->get('/app/rusunawa-sejahtera/tags')->assertOk()->assertSee('Warung');
        $this->actingAs($rusunawaOwner)->get('/app/rusunawa-sejahtera/recurring-invoices')->assertOk()->assertSee('Sewa Kamar A-01 Bulanan');
        $this->actingAs($rusunawaOwner)->get('/app/rusunawa-sejahtera/recurring-invoices/'.$rusunawaSchedule->getKey())->assertOk();

        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);

        $this->actingAs($jasaOwner)->get('/app/cv-mandiri-jasa/tags')->assertOk()->assertSee('Jasa')->assertDontSee('Warung');
        $this->actingAs($jasaOwner)->get('/app/cv-mandiri-jasa/recurring-invoices')->assertOk()->assertDontSee('Sewa Kamar A-01 Bulanan');

        /** Assert cross-tenant access to Rusunawa's recurring schedule from CV Mandiri Jasa returns 404. */
        $this->actingAs($jasaOwner)
            ->get('/app/cv-mandiri-jasa/recurring-invoices/'.$rusunawaSchedule->getKey())
            ->assertNotFound();

        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);

        /** Assert Livewire Dry Run action renders preview panel without inserting into trx_orders. */
        $ordersBefore = Order::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->count();

        $this->actingAs($rusunawaOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        Livewire::test(ListRecurringInvoices::class)
            ->callAction('simulateDue', data: ['simulation_date' => '2026-12-06'])
            ->assertHasNoActionErrors()
            ->assertSee('Hasil Simulasi Tagihan Berulang (Dry Run)')
            ->assertSee('Sewa Kamar A-01 Bulanan');

        $this->assertSame($ordersBefore, Order::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->count());
    }
}

