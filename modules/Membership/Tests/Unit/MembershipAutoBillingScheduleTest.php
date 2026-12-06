<?php

declare(strict_types=1);

namespace Modules\Membership\Tests\Unit;

use App\Models\Company;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Modules\Core\Enums\CategoryType;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Category;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Membership\Enums\MembershipPlanType;
use Modules\Membership\Enums\MembershipStatus;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Models\MemberSubscription;
use Modules\Membership\Services\MembershipBillingService;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Enums\BusinessType;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Models\SaasModule;
use Modules\Transaction\Models\Order;
use Tests\TestCase;

/**
 * Unit tests verifying per-tenant timezone scheduling, next-run calculation, and zero-write dry-run simulation.
 */
class MembershipAutoBillingScheduleTest extends TestCase
{
    use RefreshDatabase;

    private MembershipBillingService $billingService;

    /**
     * Seed SaaS modules and resolve MembershipBillingService before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SaasModuleSeeder::class);
        $this->billingService = app(MembershipBillingService::class);
    }

    /**
     * Reset Carbon test clock after each test.
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    /**
     * Verify shouldRunScheduledAutoBilling enforces local HH:MM threshold and once-per-calendar-day lock.
     */
    public function test_should_run_scheduled_auto_billing_enforces_target_time_and_daily_lock(): void
    {
        [$kost] = $this->createTenantWithPlan(
            slug: 'kost-schedule-wib',
            name: 'Kost Schedule WIB',
            timezone: 'Asia/Jakarta',
            autoBillingTime: '08:30',
        );

        /** At 08:29 WIB (01:29 UTC) -> must return false because target 08:30 has not arrived. */
        $beforeTarget = CarbonImmutable::parse('2026-12-10 08:29:00', 'Asia/Jakarta');
        $this->assertFalse($this->billingService->shouldRunScheduledAutoBilling($kost, $beforeTarget));
        $this->assertSame(
            '2026-12-10 08:30:00',
            $this->billingService->getNextScheduledRunAt($kost, $beforeTarget)?->format('Y-m-d H:i:s'),
        );

        /** At 08:30 WIB -> must return true. */
        $atTarget = CarbonImmutable::parse('2026-12-10 08:30:00', 'Asia/Jakarta');
        $this->assertTrue($this->billingService->shouldRunScheduledAutoBilling($kost, $atTarget));

        /** Record today's execution timestamp -> at 08:31 WIB must return false and next run moves to tomorrow. */
        CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kost->getKey())
            ->update(['membership_auto_billing_last_run_at' => $atTarget->setTimezone('UTC')]);

        $oneMinuteLater = CarbonImmutable::parse('2026-12-10 08:31:00', 'Asia/Jakarta');
        $this->assertFalse($this->billingService->shouldRunScheduledAutoBilling($kost, $oneMinuteLater));
        $this->assertSame(
            '2026-12-11 08:30:00',
            $this->billingService->getNextScheduledRunAt($kost, $oneMinuteLater)?->format('Y-m-d H:i:s'),
        );

        /** Next calendar day at 08:30 WIB -> must return true again. */
        $nextDayTarget = CarbonImmutable::parse('2026-12-11 08:30:00', 'Asia/Jakarta');
        $this->assertTrue($this->billingService->shouldRunScheduledAutoBilling($kost, $nextDayTarget));
    }

    /**
     * Verify tenants in different Indonesian timezones (WITA vs WIB) execute independently at their local HH:MM.
     */
    public function test_should_run_scheduled_auto_billing_respects_each_tenant_timezone(): void
    {
        [$witaTenant] = $this->createTenantWithPlan(
            slug: 'gym-wita',
            name: 'Gym WITA',
            timezone: 'Asia/Makassar',
            autoBillingTime: '08:30',
        );

        [$wibTenant] = $this->createTenantWithPlan(
            slug: 'gym-wib',
            name: 'Gym WIB',
            timezone: 'Asia/Jakarta',
            autoBillingTime: '08:30',
        );

        /** 00:30 UTC is 08:30 WITA (true) and 07:30 WIB (false). */
        $utcEightThirtyWita = CarbonImmutable::parse('2026-12-10 00:30:00', 'UTC');
        $this->assertTrue($this->billingService->shouldRunScheduledAutoBilling($witaTenant, $utcEightThirtyWita));
        $this->assertFalse($this->billingService->shouldRunScheduledAutoBilling($wibTenant, $utcEightThirtyWita));

        /** 01:30 UTC is 09:30 WITA (true) and 08:30 WIB (true). */
        $utcEightThirtyWib = CarbonImmutable::parse('2026-12-10 01:30:00', 'UTC');
        $this->assertTrue($this->billingService->shouldRunScheduledAutoBilling($witaTenant, $utcEightThirtyWib));
        $this->assertTrue($this->billingService->shouldRunScheduledAutoBilling($wibTenant, $utcEightThirtyWib));
    }

    /**
     * Verify disabled auto-billing or missing membership module returns false and null next-run timestamp.
     */
    public function test_disabled_or_non_membership_tenants_are_skipped_by_schedule_checks(): void
    {
        [$kost] = $this->createTenantWithPlan(
            slug: 'kost-disabled',
            name: 'Kost Disabled',
            timezone: 'Asia/Jakarta',
            autoBillingTime: '07:00',
            enabled: false,
        );

        $noModuleCompany = Company::factory()->create([
            'name' => 'Retail Non Member',
            'slug' => 'retail-non-member',
            'is_active' => true,
        ]);

        $atEight = CarbonImmutable::parse('2026-12-10 08:00:00', 'Asia/Jakarta');

        $this->assertFalse($this->billingService->shouldRunScheduledAutoBilling($kost, $atEight));
        $this->assertNull($this->billingService->getNextScheduledRunAt($kost, $atEight));

        $this->assertFalse($this->billingService->shouldRunScheduledAutoBilling($noModuleCompany, $atEight));
        $this->assertNull($this->billingService->getNextScheduledRunAt($noModuleCompany, $atEight));
    }

    /**
     * Verify simulateDueRenewalsForCompany evaluates future reference dates, skips already-billed members, uses bcmath, and makes zero writes or HTTP calls.
     */
    public function test_simulate_due_renewals_evaluates_reference_date_without_db_writes_or_http_calls(): void
    {
        Http::fake();

        [$kost, $branch, $variant, $plan] = $this->createTenantWithPlan(
            slug: 'kost-sim-unit',
            name: 'Kost Sim Unit',
            timezone: 'Asia/Jakarta',
            autoBillingTime: '07:00',
            daysBefore: 7,
            price: '1500000.0000',
            taxRate: '10.00',
        );

        $quotaPlan = MembershipPlan::query()->withoutGlobalScope('company')->create([
            'company_id' => $kost->getKey(),
            'product_variant_id' => $variant->getKey(),
            'code' => 'QUOTA-12',
            'name' => 'Paket Privat 12 Sesi',
            'plan_type' => MembershipPlanType::VisitQuota,
            'duration_days' => null,
            'visit_quota' => 12,
            'price' => '1200000.0000',
            'allow_freeze' => false,
            'max_freeze_days' => 0,
            'is_active' => true,
        ]);

        $dueMember = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $kost->getKey(),
            'code' => 'C-DUE',
            'name' => 'Budi Akan Jatuh Tempo',
            'phone' => '081211110001',
            'is_customer' => true,
            'is_member' => true,
        ]);

        $alreadyBilledMember = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $kost->getKey(),
            'code' => 'C-BILLED',
            'name' => 'Siti Sudah Tertagih',
            'phone' => '081211110002',
            'is_customer' => true,
            'is_member' => true,
        ]);

        $notDueMember = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $kost->getKey(),
            'code' => 'C-LATER',
            'name' => 'Andi Masih Lama',
            'phone' => '081211110003',
            'is_customer' => true,
            'is_member' => true,
        ]);

        $quotaLowMember = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $kost->getKey(),
            'code' => 'C-QUOTA',
            'name' => 'Dina Sisa 1 Sesi',
            'phone' => '081211110004',
            'is_customer' => true,
            'is_member' => true,
        ]);

        /** Expires 2026-12-26 -> when reference date is 2026-12-20, it is H-6 (within H-7). */
        MemberSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $kost->getKey(),
            'contact_id' => $dueMember->getKey(),
            'membership_plan_id' => $plan->getKey(),
            'branch_id' => $branch->getKey(),
            'member_code' => 'MBR-SIM-01',
            'unit_label' => 'Kamar A-01',
            'qr_token' => 'qr_sim_01',
            'status' => MembershipStatus::Active,
            'starts_at' => CarbonImmutable::parse('2026-11-26 00:00:00', 'Asia/Jakarta')->setTimezone('UTC'),
            'expires_at' => CarbonImmutable::parse('2026-12-26 12:00:00', 'Asia/Jakarta')->setTimezone('UTC'),
        ]);

        /** Expires 2026-12-24, already has an open unpaid renewal invoice. */
        $billedSub = MemberSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $kost->getKey(),
            'contact_id' => $alreadyBilledMember->getKey(),
            'membership_plan_id' => $plan->getKey(),
            'branch_id' => $branch->getKey(),
            'member_code' => 'MBR-SIM-02',
            'qr_token' => 'qr_sim_02',
            'status' => MembershipStatus::Active,
            'starts_at' => CarbonImmutable::parse('2026-11-24 00:00:00', 'Asia/Jakarta')->setTimezone('UTC'),
            'expires_at' => CarbonImmutable::parse('2026-12-24 12:00:00', 'Asia/Jakarta')->setTimezone('UTC'),
        ]);

        $existingOrder = $this->billingService->generateRenewalInvoice($billedSub, sendWhatsapp: false);
        $this->assertInstanceOf(Order::class, $existingOrder);

        /** Expires 2027-01-15 -> NOT due when simulating 2026-12-20. */
        MemberSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $kost->getKey(),
            'contact_id' => $notDueMember->getKey(),
            'membership_plan_id' => $plan->getKey(),
            'branch_id' => $branch->getKey(),
            'member_code' => 'MBR-SIM-03',
            'qr_token' => 'qr_sim_03',
            'status' => MembershipStatus::Active,
            'starts_at' => CarbonImmutable::parse('2026-12-15 00:00:00', 'Asia/Jakarta')->setTimezone('UTC'),
            'expires_at' => CarbonImmutable::parse('2027-01-15 12:00:00', 'Asia/Jakarta')->setTimezone('UTC'),
        ]);

        /** Visit-quota member with 1 session remaining -> always eligible for renewal simulation. */
        MemberSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $kost->getKey(),
            'contact_id' => $quotaLowMember->getKey(),
            'membership_plan_id' => $quotaPlan->getKey(),
            'branch_id' => $branch->getKey(),
            'member_code' => 'MBR-SIM-04',
            'qr_token' => 'qr_sim_04',
            'status' => MembershipStatus::Active,
            'starts_at' => CarbonImmutable::parse('2026-12-01 00:00:00', 'Asia/Jakarta')->setTimezone('UTC'),
            'expires_at' => null,
            'remaining_visits' => 1,
        ]);

        $ordersBeforeCount = Order::query()->withoutGlobalScope('company')->count();

        $simulationDate = CarbonImmutable::parse('2026-12-20 23:59:59', 'Asia/Jakarta');
        $result = $this->billingService->simulateDueRenewalsForCompany($kost, $simulationDate);

        $this->assertSame('20 Dec 2026', $result['reference_date_formatted']);
        $this->assertSame('27 Dec 2026', $result['cutoff_date_formatted']);
        $this->assertSame(2, $result['eligible_count']);
        $this->assertSame(1, $result['skipped_already_billed_count']);
        $this->assertSame(1, $result['skipped_not_due_count']);

        $this->assertCount(2, $result['eligible_items']);
        $this->assertSame('Budi Akan Jatuh Tempo', $result['eligible_items'][0]['member_name']);
        $this->assertSame('Jatuh tempo dalam H-6', $result['eligible_items'][0]['reason']);
        $this->assertSame('Rp 1.650.000', $result['eligible_items'][0]['estimated_amount_formatted']);

        $this->assertSame('Dina Sisa 1 Sesi', $result['eligible_items'][1]['member_name']);
        $this->assertSame('1 sesi', $result['eligible_items'][1]['remaining_quota']);
        $this->assertSame('Sisa kuota 1 sesi', $result['eligible_items'][1]['reason']);

        $this->assertCount(2, $result['skipped_items']);
        $this->assertStringContainsString($existingOrder->order_number, $result['skipped_items'][0]['reason']);
        $this->assertSame('Belum masuk rentang H-7', $result['skipped_items'][1]['reason']);

        /** Assert ZERO orders created and ZERO Fonnte HTTP requests sent. */
        $this->assertSame($ordersBeforeCount, Order::query()->withoutGlobalScope('company')->count());
        Http::assertNothingSent();
    }

    /**
     * Verify generateDueRenewalsForCompany respects company_settings.membership_auto_billing_send_whatsapp and markAsScheduledRun.
     */
    public function test_generate_due_renewals_respects_default_whatsapp_toggle_and_scheduled_run_marker(): void
    {
        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true], 200),
        ]);

        [$kost, $branch, $variant, $plan] = $this->createTenantWithPlan(
            slug: 'kost-wa-flag',
            name: 'Kost WA Flag',
            timezone: 'Asia/Jakarta',
            autoBillingTime: '07:00',
            daysBefore: 7,
            sendWhatsapp: false,
            fonnteToken: 'secret-fonnte-token',
        );

        $contact = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $kost->getKey(),
            'code' => 'C-WA-1',
            'name' => 'Rama',
            'phone' => '081233334444',
            'is_customer' => true,
            'is_member' => true,
        ]);

        MemberSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $kost->getKey(),
            'contact_id' => $contact->getKey(),
            'membership_plan_id' => $plan->getKey(),
            'branch_id' => $branch->getKey(),
            'member_code' => 'MBR-WA-01',
            'qr_token' => 'qr_wa_01',
            'status' => MembershipStatus::Active,
            'starts_at' => now()->subDays(25),
            'expires_at' => now()->addDays(3),
        ]);

        /** When sendWhatsapp is null, service reads membership_auto_billing_send_whatsapp (false) -> 0 Fonnte calls. */
        $summary = $this->billingService->generateDueRenewalsForCompany(
            company: $kost,
            actor: null,
            sendWhatsapp: null,
            referenceDate: null,
            markAsScheduledRun: true,
        );

        $this->assertSame(1, $summary['created_count']);
        $this->assertSame(0, $summary['whatsapp_sent_count']);
        Http::assertNothingSent();

        $settings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kost->getKey())
            ->firstOrFail();

        $this->assertNotNull($settings->membership_auto_billing_last_run_at);
    }

    /**
     * Provision a membership-enabled tenant company with configurable schedule settings and a default duration plan.
     *
     * @return array{0: Company, 1: Branch, 2: ProductVariant, 3: MembershipPlan}
     */
    private function createTenantWithPlan(
        string $slug,
        string $name,
        string $timezone,
        string $autoBillingTime,
        bool $enabled = true,
        int $daysBefore = 7,
        bool $sendWhatsapp = true,
        string $price = '1000000.0000',
        string $taxRate = '0.00',
        ?string $fonnteToken = null,
    ): array {
        $company = Company::factory()->create([
            'name' => $name,
            'slug' => $slug,
            'business_type' => BusinessType::Hybrid->value,
            'is_active' => true,
        ]);

        CompanySetting::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'timezone' => $timezone,
            'tax_rate' => $taxRate,
            'fonnte_token' => $fonnteToken,
            'membership_auto_billing_enabled' => $enabled,
            'membership_renewal_days_before' => $daysBefore,
            'membership_auto_billing_time' => $autoBillingTime,
            'membership_auto_billing_send_whatsapp' => $sendWhatsapp,
        ]);

        $membershipModule = SaasModule::query()->where('slug', 'membership')->firstOrFail();
        app(ActivateCompanyModulesAction::class)->execute(
            company: $company,
            moduleIds: [$membershipModule->getKey()],
            expiresAt: now()->addYear(),
            status: CompanyModuleStatus::Active,
        );

        $branch = Branch::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => 'MAIN',
            'name' => $name.' Utama',
            'is_main' => true,
        ]);

        $category = Category::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'name' => 'Paket',
            'type' => CategoryType::Membership,
        ]);

        $product = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'category_id' => $category->getKey(),
            'name' => 'Paket '.$name,
            'slug' => 'paket-'.$slug,
            'type' => ProductType::Membership,
            'track_stock' => false,
            'show_on_web' => false,
        ]);

        $variant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_id' => $product->getKey(),
            'name' => 'Utama',
            'sku' => strtoupper($slug).'-01',
            'unit' => ProductUnit::Paket,
            'cost_price' => '0.0000',
            'selling_price' => $price,
            'is_active' => true,
        ]);

        $plan = MembershipPlan::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_variant_id' => $variant->getKey(),
            'code' => strtoupper($slug).'-PLAN',
            'name' => 'Paket Bulanan '.$name,
            'plan_type' => MembershipPlanType::Duration,
            'duration_days' => 30,
            'visit_quota' => null,
            'price' => $price,
            'allow_freeze' => false,
            'max_freeze_days' => 0,
            'is_active' => true,
        ]);

        return [$company, $branch, $variant, $plan];
    }
}
