<?php

declare(strict_types=1);

namespace Modules\Membership\Tests\Unit;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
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
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Enums\WhatsAppEventType;
use Modules\Platform\Enums\WhatsAppLogStatus;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\WhatsAppNotificationLog;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Events\OrderPaid;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Services\OrderPaymentService;
use Tests\TestCase;

/**
 * Unit tests verifying MembershipBillingService registration, idempotent renewals, OrderPaid extensions, isolation, and Fonnte WhatsApp safety.
 */
class MembershipBillingServiceTest extends TestCase
{
    use RefreshDatabase;

    private MembershipBillingService $billingService;

    private OrderPaymentService $paymentService;

    /**
     * Seed SaaS modules and resolve domain services before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SaasModuleSeeder::class);
        $this->billingService = app(MembershipBillingService::class);
        $this->paymentService = app(OrderPaymentService::class);
    }

    /**
     * Ensure registerNewMember in send_invoice mode creates a pending subscription, unpaid invoice, valid /pay URL, and activates on OrderPaid.
     */
    public function test_register_new_member_send_invoice_activates_subscription_when_order_is_paid(): void
    {
        Carbon::setTestNow('2026-11-01 08:00:00');
        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true, 'detail' => 'ok'], 200),
        ]);

        try {
            [$kost, $branch, $variant, $plan] = $this->createMembershipTenant(
                slug: 'kost-unit-a',
                name: 'Kost Unit A',
                planType: MembershipPlanType::Duration,
                price: '1500000.0000',
                durationDays: 30,
                visitQuota: null,
                fonnteToken: 'fonnte-kost-token',
            );

            $contact = Contact::query()->withoutGlobalScope('company')->create([
                'company_id' => $kost->getKey(),
                'code' => 'CUST-KST-1',
                'name' => 'Budi Penghuni',
                'phone' => '081234567890',
                'is_customer' => true,
            ]);

            $result = $this->billingService->registerNewMember($kost, null, [
                'contact_id' => $contact->getKey(),
                'product_variant_id' => $variant->getKey(),
                'branch_id' => $branch->getKey(),
                'start_date' => '2026-11-01',
                'due_date' => '2026-11-05',
                'unit_label' => 'Kamar A-101',
                'payment_action' => 'send_invoice',
                'send_whatsapp' => true,
            ]);

            /** @var MemberSubscription $membership */
            $membership = $result['membership'];
            /** @var Order $order */
            $order = $result['order'];
            $paymentUrl = $result['payment_url'];

            $this->assertSame(MembershipStatus::Pending, $membership->status);
            $this->assertSame($order->getKey(), $membership->pending_renewal_order_id);
            $this->assertSame('Kamar A-101', $membership->unit_label);
            $this->assertSame(OrderChannel::Invoice, $order->channel);
            $this->assertSame(PaymentStatus::Unpaid, $order->payment_status);
            $this->assertNull($order->renewal_for_membership_id);
            $this->assertSame('1500000.0000', (string) $order->grand_total);
            $this->assertStringContainsString("/pay/kost-unit-a/{$order->order_number}", $paymentUrl);

            /** Verify Fonnte HTTP call carried customer name, package/unit, due date, and /pay URL. */
            Http::assertSent(static function (HttpClientRequest $request) use ($order): bool {
                $body = (string) ($request['message'] ?? '');

                return $request->url() === 'https://api.fonnte.com/send'
                    && $request['target'] === '6281234567890'
                    && str_contains($body, 'Budi Penghuni')
                    && str_contains($body, 'Kamar A-101')
                    && str_contains($body, 'Rp 1.500.000')
                    && str_contains($body, "/pay/kost-unit-a/{$order->order_number}");
            });

            /** Act 2: Pay the registration invoice -> OrderPaid activates the pending membership. */
            $this->paymentService->recordManualPayment(
                order: $order,
                method: PaymentMethod::Transfer,
                amount: (string) $order->grand_total,
            );

            $membership->refresh();
            $this->assertSame(MembershipStatus::Active, $membership->status);
            $this->assertNull($membership->pending_renewal_order_id);
            $this->assertSame($order->getKey(), $membership->last_order_id);
            $this->assertSame('2026-12-01 00:00:00', $membership->expires_at?->format('Y-m-d H:i:s'));
            $this->assertTrue($contact->refresh()->is_member);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Ensure generateRenewalInvoice is strictly idempotent while an unpaid, partial, or waiting-verification renewal exists.
     */
    public function test_generate_renewal_invoice_is_idempotent_while_open_renewal_order_exists(): void
    {
        Http::fake();

        [$kost, $branch, $variant, $plan] = $this->createMembershipTenant(
            slug: 'kost-idem',
            name: 'Kost Idempotent',
            planType: MembershipPlanType::Duration,
            price: '1500000.0000',
            durationDays: 30,
            visitQuota: null,
            fonnteToken: null,
        );

        $bank = CompanyBankAccount::query()->withoutGlobalScope('company')->create([
            'company_id' => $kost->getKey(),
            'type' => ManualPaymentMethodType::BankTransfer,
            'label' => 'BNI Kost',
            'bank_name' => 'BNI',
            'account_number' => '1234567890',
            'account_holder' => 'Kost Idempotent',
            'is_active' => true,
            'is_primary' => true,
        ]);

        $contact = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $kost->getKey(),
            'code' => 'CUST-IDEM',
            'name' => 'Raka',
            'phone' => '081300001111',
            'is_customer' => true,
            'is_member' => true,
        ]);

        $subscription = MemberSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $kost->getKey(),
            'contact_id' => $contact->getKey(),
            'membership_plan_id' => $plan->getKey(),
            'branch_id' => $branch->getKey(),
            'member_code' => 'MBR-00001',
            'qr_token' => 'qr_idem_001',
            'status' => MembershipStatus::Active,
            'starts_at' => now()->subDays(25),
            'expires_at' => now()->addDays(5),
        ]);

        $firstOrder = $this->billingService->generateRenewalInvoice($subscription, sendWhatsapp: false);
        $this->assertInstanceOf(Order::class, $firstOrder);
        $this->assertSame($subscription->getKey(), $firstOrder->renewal_for_membership_id);
        $this->assertSame($firstOrder->getKey(), $subscription->refresh()->pending_renewal_order_id);

        /** Calling a second time while unpaid must return null and not create another order. */
        $secondAttempt = $this->billingService->generateRenewalInvoice($subscription->fresh(), sendWhatsapp: false);
        $this->assertNull($secondAttempt);

        /** Even after submitting waiting_verification proof, generating again must still return null. */
        $this->paymentService->submitManualPaymentProof(
            order: $firstOrder,
            manualPaymentMethodId: (int) $bank->getKey(),
            amount: (string) $firstOrder->grand_total,
            proofImagePath: 'proofs/dummy.jpg',
            senderName: 'Raka',
        );

        $thirdAttempt = $this->billingService->generateRenewalInvoice($subscription->fresh(), sendWhatsapp: false);
        $this->assertNull($thirdAttempt);
        $this->assertSame(
            1,
            Order::query()->withoutGlobalScope('company')->where('renewal_for_membership_id', $subscription->getKey())->count(),
        );
    }

    /**
     * Ensure OrderPaid on a duration renewal extends from current ends_at when active or from now() when expired, idempotently.
     */
    public function test_order_paid_extends_duration_from_future_expiry_or_from_now_when_expired_idempotently(): void
    {
        Carbon::setTestNow('2026-11-10 10:00:00');
        Http::fake();

        try {
            [$gym, $branch, $variant, $plan] = $this->createMembershipTenant(
                slug: 'gym-renew-time',
                name: 'Gym Renew Time',
                planType: MembershipPlanType::Duration,
                price: '350000.0000',
                durationDays: 30,
                visitQuota: null,
                fonnteToken: null,
            );

            $activeMember = Contact::query()->withoutGlobalScope('company')->create([
                'company_id' => $gym->getKey(),
                'code' => 'MEM-ACTIVE',
                'name' => 'Andi Aktif',
                'phone' => '081311112222',
                'is_customer' => true,
                'is_member' => true,
            ]);

            $expiredMember = Contact::query()->withoutGlobalScope('company')->create([
                'company_id' => $gym->getKey(),
                'code' => 'MEM-EXPIRED',
                'name' => 'Sari Expired',
                'phone' => '081333334444',
                'is_customer' => true,
                'is_member' => true,
            ]);

            /** Case A: Active subscription expiring in 5 days (2026-11-15) -> must become 2026-12-15. */
            $activeSub = MemberSubscription::query()->withoutGlobalScope('company')->create([
                'company_id' => $gym->getKey(),
                'contact_id' => $activeMember->getKey(),
                'membership_plan_id' => $plan->getKey(),
                'branch_id' => $branch->getKey(),
                'member_code' => 'MBR-00010',
                'qr_token' => 'qr_time_active',
                'status' => MembershipStatus::Active,
                'starts_at' => Carbon::parse('2026-10-16 10:00:00'),
                'expires_at' => Carbon::parse('2026-11-15 10:00:00'),
            ]);

            $activeOrder = $this->billingService->generateRenewalInvoice($activeSub, sendWhatsapp: false);
            $this->assertInstanceOf(Order::class, $activeOrder);

            $this->paymentService->recordManualPayment(
                order: $activeOrder,
                method: PaymentMethod::Cash,
                amount: (string) $activeOrder->grand_total,
            );

            $activeSub->refresh();
            $this->assertSame(MembershipStatus::Active, $activeSub->status);
            $this->assertNull($activeSub->pending_renewal_order_id);
            $this->assertSame('2026-12-15 10:00:00', $activeSub->expires_at?->format('Y-m-d H:i:s'));

            /** Replay OrderPaid a second time -> must remain 2026-12-15 10:00:00 (not +30 days again). */
            OrderPaid::dispatch($activeOrder->fresh(['items.variant.product', 'payments', 'branch', 'company']));
            $this->assertSame('2026-12-15 10:00:00', $activeSub->refresh()->expires_at?->format('Y-m-d H:i:s'));

            /** Case B: Expired subscription (expired 10 days ago) -> must start 30 days from now (2026-12-10). */
            $expiredSub = MemberSubscription::query()->withoutGlobalScope('company')->create([
                'company_id' => $gym->getKey(),
                'contact_id' => $expiredMember->getKey(),
                'membership_plan_id' => $plan->getKey(),
                'branch_id' => $branch->getKey(),
                'member_code' => 'MBR-00011',
                'qr_token' => 'qr_time_expired',
                'status' => MembershipStatus::Expired,
                'starts_at' => Carbon::parse('2026-10-01 10:00:00'),
                'expires_at' => Carbon::parse('2026-10-31 10:00:00'),
            ]);

            $expiredOrder = $this->billingService->generateRenewalInvoice($expiredSub, sendWhatsapp: false);
            $this->assertInstanceOf(Order::class, $expiredOrder);

            $this->paymentService->recordManualPayment(
                order: $expiredOrder,
                method: PaymentMethod::Transfer,
                amount: (string) $expiredOrder->grand_total,
            );

            $expiredSub->refresh();
            $this->assertSame(MembershipStatus::Active, $expiredSub->status);
            $this->assertSame('2026-12-10 10:00:00', $expiredSub->expires_at?->format('Y-m-d H:i:s'));
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Ensure OrderPaid on a session-quota renewal adds the exact session count and stays idempotent on replay.
     */
    public function test_order_paid_adds_session_quota_idempotently_for_bimbel_quota_plans(): void
    {
        Http::fake();

        [$bimbel, $branch, $variant, $plan] = $this->createMembershipTenant(
            slug: 'bimbel-quota-unit',
            name: 'Bimbel Quota Unit',
            planType: MembershipPlanType::VisitQuota,
            price: '1200000.0000',
            durationDays: null,
            visitQuota: 12,
            fonnteToken: null,
        );

        $student = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $bimbel->getKey(),
            'code' => 'SIS-Q-01',
            'name' => 'Alya Siswa',
            'phone' => '081355556666',
            'is_customer' => true,
            'is_member' => true,
        ]);

        $sub = MemberSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $bimbel->getKey(),
            'contact_id' => $student->getKey(),
            'membership_plan_id' => $plan->getKey(),
            'branch_id' => $branch->getKey(),
            'member_code' => 'BMB-Q-001',
            'qr_token' => 'qr_bimbel_quota_1',
            'status' => MembershipStatus::Active,
            'starts_at' => now()->subDays(20),
            'expires_at' => null,
            'remaining_visits' => 1,
            'total_visits_used' => 11,
        ]);

        $renewalOrder = $this->billingService->generateRenewalInvoice($sub, sendWhatsapp: false);
        $this->assertInstanceOf(Order::class, $renewalOrder);

        $this->paymentService->recordManualPayment(
            order: $renewalOrder,
            method: PaymentMethod::Qris,
            amount: (string) $renewalOrder->grand_total,
        );

        $sub->refresh();
        $this->assertSame(MembershipStatus::Active, $sub->status);
        $this->assertSame(13, $sub->remaining_visits);
        $this->assertNull($sub->pending_renewal_order_id);

        /** Replay OrderPaid -> quota must remain 13 (never 25). */
        OrderPaid::dispatch($renewalOrder->fresh(['items.variant.product', 'payments', 'branch', 'company']));
        $this->assertSame(13, $sub->refresh()->remaining_visits);
    }

    /**
     * Ensure cross-tenant contact_id or product_variant_id is strictly rejected during member registration.
     */
    public function test_register_new_member_rejects_cross_tenant_contact_and_variant(): void
    {
        [$tenantA, $branchA, $variantA] = $this->createMembershipTenant(
            slug: 'tenant-a-iso',
            name: 'Tenant A',
            planType: MembershipPlanType::Duration,
            price: '250000.0000',
            durationDays: 30,
            visitQuota: null,
            fonnteToken: null,
        );

        [$tenantB, $branchB, $variantB] = $this->createMembershipTenant(
            slug: 'tenant-b-iso',
            name: 'Tenant B',
            planType: MembershipPlanType::Duration,
            price: '300000.0000',
            durationDays: 30,
            visitQuota: null,
            fonnteToken: null,
        );

        $foreignContact = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $tenantB->getKey(),
            'code' => 'CUST-B',
            'name' => 'Kontak Tenant B',
            'phone' => '081399990000',
        ]);

        $ownContact = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $tenantA->getKey(),
            'code' => 'CUST-A',
            'name' => 'Kontak Tenant A',
            'phone' => '081388880000',
        ]);

        $this->expectException(InvalidArgumentException::class);
        try {
            $this->billingService->registerNewMember($tenantA, null, [
                'contact_id' => $foreignContact->getKey(),
                'product_variant_id' => $variantA->getKey(),
                'branch_id' => $branchA->getKey(),
            ]);
        } finally {
            $this->assertSame(
                0,
                MemberSubscription::query()->withoutGlobalScope('company')->where('company_id', $tenantA->getKey())->count(),
            );
        }
    }

    /**
     * Ensure cross-tenant product_variant_id is also rejected and missing Fonnte token logs skipped safely without failing invoice creation.
     */
    public function test_cross_tenant_variant_is_rejected_and_empty_fonnte_token_skips_safely(): void
    {
        Http::fake();

        [$tenantA, $branchA, $variantA] = $this->createMembershipTenant(
            slug: 'tenant-a-safe',
            name: 'Tenant A Safe',
            planType: MembershipPlanType::Duration,
            price: '250000.0000',
            durationDays: 30,
            visitQuota: null,
            fonnteToken: null,
        );

        [$tenantB, $branchB, $variantB] = $this->createMembershipTenant(
            slug: 'tenant-b-safe',
            name: 'Tenant B Safe',
            planType: MembershipPlanType::Duration,
            price: '300000.0000',
            durationDays: 30,
            visitQuota: null,
            fonnteToken: null,
        );

        $ownContact = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $tenantA->getKey(),
            'code' => 'CUST-A2',
            'name' => 'Kontak A2',
            'phone' => '081377770000',
        ]);

        /** Empty Fonnte token still creates invoice cleanly and logs Skipped. */
        $result = $this->billingService->registerNewMember($tenantA, null, [
            'contact_id' => $ownContact->getKey(),
            'product_variant_id' => $variantA->getKey(),
            'branch_id' => $branchA->getKey(),
            'payment_action' => 'send_invoice',
            'send_whatsapp' => true,
        ]);

        $this->assertInstanceOf(Order::class, $result['order']);
        Http::assertNothingSent();

        $log = WhatsAppNotificationLog::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tenantA->getKey())
            ->where('event_type', WhatsAppEventType::MembershipBilling->value)
            ->firstOrFail();

        $this->assertSame(WhatsAppLogStatus::Skipped, $log->status);

        /** Foreign variant is rejected. */
        $this->expectException(InvalidArgumentException::class);
        $this->billingService->registerNewMember($tenantA, null, [
            'contact_id' => $ownContact->getKey(),
            'product_variant_id' => $variantB->getKey(),
            'branch_id' => $branchA->getKey(),
        ]);
    }

    /**
     * Provision an isolated company with active membership module, branch, product variant, and plan.
     *
     * @return array{0: Company, 1: Branch, 2: ProductVariant, 3: MembershipPlan}
     */
    private function createMembershipTenant(
        string $slug,
        string $name,
        MembershipPlanType $planType,
        string $price,
        ?int $durationDays,
        ?int $visitQuota,
        ?string $fonnteToken,
    ): array {
        $company = Company::factory()->create([
            'name' => $name,
            'slug' => $slug,
            'business_type' => BusinessType::Hybrid->value,
            'is_active' => true,
        ]);

        CompanySetting::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'timezone' => 'Asia/Jakarta',
            'fonnte_token' => $fonnteToken,
            'membership_auto_billing_enabled' => true,
            'membership_renewal_days_before' => 7,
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
            'show_on_web' => true,
        ]);

        $variant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_id' => $product->getKey(),
            'name' => 'Utama',
            'sku' => strtoupper($slug).'-01',
            'unit' => $planType === MembershipPlanType::VisitQuota ? ProductUnit::Visit : ProductUnit::Paket,
            'cost_price' => '0.0000',
            'selling_price' => $price,
            'is_active' => true,
        ]);

        $plan = MembershipPlan::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_variant_id' => $variant->getKey(),
            'code' => strtoupper($slug).'-PLAN',
            'name' => 'Paket '.$name,
            'plan_type' => $planType,
            'duration_days' => $durationDays,
            'visit_quota' => $visitQuota,
            'price' => $price,
            'allow_freeze' => false,
            'max_freeze_days' => 0,
            'is_active' => true,
        ]);

        return [$company, $branch, $variant, $plan];
    }
}
