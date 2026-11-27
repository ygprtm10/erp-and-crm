<?php

declare(strict_types=1);

namespace Modules\Membership\Tests\Unit;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Models\SaasModule;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Events\OrderPaid;
use Modules\Transaction\Models\OrderLog;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Tests\TestCase;

/**
 * Integration tests verifying OrderPaid activates and renews memberships idempotently per tenant module entitlement.
 */
class ActivateMembershipOnOrderPaidListenerTest extends TestCase
{
    use RefreshDatabase;

    private OrderCreationService $orderCreationService;

    private OrderPaymentService $orderPaymentService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SaasModuleSeeder::class);
        $this->orderCreationService = app(OrderCreationService::class);
        $this->orderPaymentService = app(OrderPaymentService::class);
    }

    /**
     * Ensure settling a membership order in a tenant without accounting module activates and renews subscriptions idempotently.
     */
    public function test_order_paid_activates_and_renews_membership_idempotently_without_accounting_module(): void
    {
        Carbon::setTestNow('2026-11-01 09:00:00');

        try {
            $gym = Company::factory()->create(['slug' => 'gym-order', 'business_type' => 'gym']);
            $membershipModule = SaasModule::query()->where('slug', 'membership')->firstOrFail();

            app(ActivateCompanyModulesAction::class)->execute(
                company: $gym,
                moduleIds: [$membershipModule->getKey()],
                expiresAt: now()->addYear(),
                status: CompanyModuleStatus::Active,
            );

            $branch = Branch::query()->withoutGlobalScope('company')->create([
                'company_id' => $gym->getKey(),
                'code' => 'MAIN',
                'name' => 'Gym Utama',
                'is_main' => true,
            ]);

            $contact = Contact::query()->withoutGlobalScope('company')->create([
                'company_id' => $gym->getKey(),
                'code' => 'CUST-GYM-01',
                'name' => 'Rudi Hartono',
                'is_customer' => true,
                'is_vendor' => false,
                'is_member' => false,
            ]);

            $variant = $this->createMembershipVariant($gym, 'GYM-M30', '350000.0000');

            $plan = MembershipPlan::query()->withoutGlobalScope('company')->create([
                'company_id' => $gym->getKey(),
                'product_variant_id' => $variant->getKey(),
                'code' => 'GYM-MONTHLY-30',
                'name' => 'Paket Bulanan 30 Hari',
                'plan_type' => MembershipPlanType::Duration,
                'duration_days' => 30,
                'visit_quota' => null,
                'price' => '350000.0000',
                'allow_freeze' => true,
                'max_freeze_days' => 14,
                'is_active' => true,
            ]);

            /** First order with quantity 2 grants 60 days upon payment settlement. */
            $firstOrder = $this->orderCreationService->createOrder(
                company: $gym,
                branch: $branch,
                channel: OrderChannel::Membership,
                items: [
                    ['product_variant_id' => $variant->getKey(), 'qty' => '2.00'],
                ],
                contact: $contact,
            );

            $this->orderPaymentService->recordManualPayment(
                order: $firstOrder,
                method: PaymentMethod::Cash,
                amount: (string) $firstOrder->grand_total,
            );

            $subscription = MemberSubscription::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $gym->getKey())
                ->where('contact_id', $contact->getKey())
                ->where('membership_plan_id', $plan->getKey())
                ->firstOrFail();

            $this->assertSame(MembershipStatus::Active, $subscription->status);
            $this->assertSame($firstOrder->getKey(), $subscription->last_order_id);
            $this->assertSame('2026-12-31 09:00:00', $subscription->expires_at?->format('Y-m-d H:i:s'));
            $this->assertTrue($contact->refresh()->is_member);

            $activationLogsCount = OrderLog::query()
                ->withoutGlobalScope('company')
                ->where('order_id', $firstOrder->getKey())
                ->where('event', 'membership_activated')
                ->count();
            $this->assertSame(1, $activationLogsCount);

            /** Replay OrderPaid for the same order to verify strict idempotency. */
            OrderPaid::dispatch($firstOrder->fresh(['items.variant.product', 'payments', 'branch', 'company']));

            $this->assertSame(
                '2026-12-31 09:00:00',
                $subscription->refresh()->expires_at?->format('Y-m-d H:i:s'),
            );
            $this->assertSame(
                1,
                OrderLog::query()
                    ->withoutGlobalScope('company')
                    ->where('order_id', $firstOrder->getKey())
                    ->where('event', 'membership_activated')
                    ->count(),
            );

            /** Settling a second order renews and extends the existing active subscription by another 30 days. */
            $secondOrder = $this->orderCreationService->createOrder(
                company: $gym,
                branch: $branch,
                channel: OrderChannel::Membership,
                items: [
                    ['product_variant_id' => $variant->getKey(), 'qty' => '1.00'],
                ],
                contact: $contact,
            );

            $this->orderPaymentService->recordManualPayment(
                order: $secondOrder,
                method: PaymentMethod::Transfer,
                amount: (string) $secondOrder->grand_total,
            );

            $this->assertSame(
                '2027-01-30 09:00:00',
                $subscription->refresh()->expires_at?->format('Y-m-d H:i:s'),
            );
            $this->assertSame($secondOrder->getKey(), $subscription->last_order_id);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Ensure tenants without an active membership module never create subscriptions on OrderPaid.
     */
    public function test_order_paid_ignores_tenants_without_active_membership_module(): void
    {
        $toko = Company::factory()->create(['slug' => 'toko-no-mem', 'business_type' => 'retail']);
        $branch = Branch::query()->withoutGlobalScope('company')->create([
            'company_id' => $toko->getKey(),
            'code' => 'MAIN',
            'name' => 'Toko Utama',
            'is_main' => true,
        ]);

        $contact = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $toko->getKey(),
            'code' => 'CUST-01',
            'name' => 'Budi',
            'is_customer' => true,
            'is_vendor' => false,
            'is_member' => false,
        ]);

        $variant = $this->createMembershipVariant($toko, 'RETAIL-ITEM', '75000.0000');

        $order = $this->orderCreationService->createOrder(
            company: $toko,
            branch: $branch,
            channel: OrderChannel::Pos,
            items: [
                ['product_variant_id' => $variant->getKey(), 'qty' => '1.00'],
            ],
            contact: $contact,
        );

        $this->orderPaymentService->recordManualPayment(
            order: $order,
            method: PaymentMethod::Cash,
            amount: (string) $order->grand_total,
        );

        $this->assertSame(
            0,
            MemberSubscription::query()->withoutGlobalScope('company')->where('company_id', $toko->getKey())->count(),
        );
        $this->assertFalse($contact->refresh()->is_member);
    }

    /**
     * Create a non-stock-tracked catalog variant for order integration testing.
     */
    private function createMembershipVariant(Company $company, string $sku, string $price): ProductVariant
    {
        $category = Category::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'name' => 'Paket',
            'type' => CategoryType::Membership,
        ]);

        $product = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'category_id' => $category->getKey(),
            'name' => 'Produk '.$sku,
            'slug' => strtolower($sku),
            'type' => ProductType::Membership,
            'track_stock' => false,
            'show_on_web' => true,
        ]);

        return ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_id' => $product->getKey(),
            'name' => 'Varian '.$sku,
            'sku' => $sku,
            'unit' => ProductUnit::Paket,
            'cost_price' => '0.0000',
            'selling_price' => $price,
            'is_active' => true,
        ]);
    }
}

