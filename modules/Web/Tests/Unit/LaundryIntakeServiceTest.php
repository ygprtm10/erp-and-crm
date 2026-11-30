<?php

declare(strict_types=1);

namespace Modules\Web\Tests\Unit;

use App\Models\Company;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Modules\Accounting\Actions\SeedDefaultAccountsAction;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Core\Enums\DiscountType;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Core\Models\Voucher;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Platform\Models\SaasModule;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Models\Order;
use Modules\Web\Services\LaundryIntakeService;
use Modules\Web\Services\LaundryOperationsService;
use Tests\TestCase;

/**
 * Unit tests verifying LaundryIntakeService validation, bcmath precision, 3 payment schemes, and tenant isolation.
 */
class LaundryIntakeServiceTest extends TestCase
{
    use RefreshDatabase;

    private LaundryIntakeService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SaasModuleSeeder::class);
        $this->service = app(LaundryIntakeService::class);
    }

    /**
     * Ensure pay_later creates a processing laundry order with initial stage Diterima and exact bcmath decimal weight.
     */
    public function test_create_laundry_order_pay_later_with_decimal_weight_and_without_pos_module(): void
    {
        [$company, $actor, $branch, $contact, $kgVariant, $pcsVariant] = $this->createLaundryTenant('laundry-pay-later');

        /** 2.75 kg * 8,000.0000 = 22,000.0000; 1 pcs * 35,000.0000 = 35,000.0000; Total = 57,000.0000 */
        $order = $this->service->createLaundryOrder($company, $actor, [
            'branch_id' => $branch->getKey(),
            'contact_id' => $contact->getKey(),
            'items' => [
                ['product_variant_id' => $kgVariant->getKey(), 'qty' => '2.75', 'notes' => 'Pewangi lavender'],
                ['product_variant_id' => $pcsVariant->getKey(), 'qty' => '1', 'notes' => 'Bedcover king'],
            ],
            'estimated_ready_at' => now()->addDays(2),
            'rack_location' => 'RAK-A1',
            'notes' => 'Pisahkan baju putih',
            'payment_option' => LaundryIntakeService::PAYMENT_PAY_LATER,
        ]);

        $this->assertFalse($company->hasActiveModule('pos'));
        $this->assertSame(OrderChannel::Laundry, $order->channel);
        $this->assertSame(OrderStatus::Processing, $order->order_status);
        $this->assertSame(PaymentStatus::Unpaid, $order->payment_status);
        $this->assertSame('57000.0000', $order->subtotal);
        $this->assertSame('57000.0000', $order->grand_total);
        $this->assertSame('RAK-A1', $order->rack_location);
        $this->assertSame('2.75', $order->items->firstWhere('product_variant_id', $kgVariant->getKey())?->qty);
        $this->assertSame('1.00', $order->items->firstWhere('product_variant_id', $pcsVariant->getKey())?->qty);
        $this->assertCount(1, $order->stages);
        $this->assertSame('Diterima', $order->stages->first()->stage_name);
        $this->assertCount(0, $order->payments);
    }

    /**
     * Ensure partial_dp records a partial manual payment while keeping order_status in processing.
     */
    public function test_create_laundry_order_with_partial_dp_sets_partial_status_and_preserves_processing(): void
    {
        [$company, $actor, $branch, $contact, $kgVariant] = $this->createLaundryTenant('laundry-dp', withAccounting: true);

        $bankAccount = CompanyBankAccount::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'type' => ManualPaymentMethodType::QrisStatic,
            'label' => 'QRIS Konter Laundry',
            'account_holder' => $company->name,
            'is_active' => true,
            'is_primary' => true,
        ]);

        /** 3.50 kg * 8,000.0000 = 28,000.0000; DP = 10,000.0000; Remaining = 18,000.0000 */
        $order = $this->service->createLaundryOrder($company, $actor, [
            'branch_id' => $branch->getKey(),
            'contact_id' => $contact->getKey(),
            'items' => [
                ['product_variant_id' => $kgVariant->getKey(), 'qty' => '3.50'],
            ],
            'estimated_ready_at' => now()->addDays(2),
            'payment_option' => LaundryIntakeService::PAYMENT_PARTIAL_DP,
            'company_bank_account_id' => $bankAccount->getKey(),
            'dp_amount' => '10000.0000',
        ]);

        $this->assertSame(OrderStatus::Processing, $order->order_status);
        $this->assertSame(PaymentStatus::Partial, $order->payment_status);
        $this->assertSame('28000.0000', $order->grand_total);
        $this->assertCount(1, $order->payments);

        $payment = $order->payments->first();
        $this->assertSame(PaymentMethod::Qris, $payment->payment_method);
        $this->assertSame(PaymentTransactionStatus::Paid, $payment->status);
        $this->assertSame('10000.0000', $payment->amount);
        $this->assertSame('18000.0000', bcsub((string) $order->grand_total, (string) $payment->amount, 4));
    }

    /**
     * Ensure full_now settles payment, posts Accounting journal, and keeps order_status in processing.
     */
    public function test_create_laundry_order_with_full_now_posts_journal_and_keeps_processing_status(): void
    {
        [$company, $actor, $branch, $contact, $kgVariant] = $this->createLaundryTenant('laundry-full', withAccounting: true);
        $cashAccount = Account::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->where('code', '1101')->firstOrFail();

        Voucher::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => 'CUCI10',
            'discount_type' => DiscountType::Percent,
            'discount_value' => '10.0000',
            'min_order_amount' => '10000.0000',
            'quota' => 50,
            'used_count' => 0,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
        ]);

        /** 2.50 kg * 8,000 = 20,000; 10% voucher = 2,000; grand_total = 18,000.0000 */
        $order = $this->service->createLaundryOrder($company, $actor, [
            'branch_id' => $branch->getKey(),
            'contact_id' => $contact->getKey(),
            'items' => [
                ['product_variant_id' => $kgVariant->getKey(), 'qty' => '2.50'],
            ],
            'voucher_code' => 'CUCI10',
            'estimated_ready_at' => now()->addDay(),
            'payment_option' => LaundryIntakeService::PAYMENT_FULL_NOW,
            'payment_method' => PaymentMethod::Cash->value,
            'payment_account_id' => $cashAccount->getKey(),
        ]);

        $this->assertSame(OrderStatus::Processing, $order->order_status);
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame('18000.0000', $order->grand_total);
        $this->assertCount(1, $order->payments);

        $journal = Journal::query()
            ->withoutGlobalScope('company')
            ->with(['items' => static fn ($query) => $query->withoutGlobalScope('company')])
            ->where('company_id', $company->getKey())
            ->where('reference_type', Order::class)
            ->where('reference_id', $order->getKey())
            ->first();

        $this->assertInstanceOf(Journal::class, $journal);

        $debitSum = '0.0000';
        $creditSum = '0.0000';
        foreach ($journal->items as $item) {
            $debitSum = bcadd($debitSum, (string) $item->debit, 4);
            $creditSum = bcadd($creditSum, (string) $item->credit, 4);
        }

        $this->assertSame('18000.0000', $debitSum);
        $this->assertSame($debitSum, $creditSum);
    }

    /**
     * Ensure validation rejects missing contact_id, non-positive quantity, fractional pcs quantity, and past ready time.
     */
    public function test_validation_rejects_missing_contact_invalid_quantity_and_past_ready_time(): void
    {
        [$company, $actor, $branch, $contact, $kgVariant, $pcsVariant] = $this->createLaundryTenant('laundry-val');

        /** Missing contact_id must be rejected. */
        try {
            $this->service->createLaundryOrder($company, $actor, [
                'branch_id' => $branch->getKey(),
                'contact_id' => null,
                'items' => [['product_variant_id' => $kgVariant->getKey(), 'qty' => '2.00']],
                'estimated_ready_at' => now()->addDay(),
            ]);
            $this->fail('Expected missing contact_id to throw InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('contact_id', $exception->getMessage());
        }

        /** Zero quantity must be rejected. */
        try {
            $this->service->createLaundryOrder($company, $actor, [
                'branch_id' => $branch->getKey(),
                'contact_id' => $contact->getKey(),
                'items' => [['product_variant_id' => $kgVariant->getKey(), 'qty' => '0']],
                'estimated_ready_at' => now()->addDay(),
            ]);
            $this->fail('Expected zero quantity to throw InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('greater than zero', $exception->getMessage());
        }

        /** Fractional quantity on discrete pcs unit must be rejected. */
        try {
            $this->service->createLaundryOrder($company, $actor, [
                'branch_id' => $branch->getKey(),
                'contact_id' => $contact->getKey(),
                'items' => [['product_variant_id' => $pcsVariant->getKey(), 'qty' => '1.50']],
                'estimated_ready_at' => now()->addDay(),
            ]);
            $this->fail('Expected fractional pcs quantity to throw InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('whole integer', $exception->getMessage());
        }

        /** Past estimated_ready_at must be rejected. */
        try {
            $this->service->createLaundryOrder($company, $actor, [
                'branch_id' => $branch->getKey(),
                'contact_id' => $contact->getKey(),
                'items' => [['product_variant_id' => $kgVariant->getKey(), 'qty' => '2.00']],
                'estimated_ready_at' => now()->subHour(),
            ]);
            $this->fail('Expected past estimated_ready_at to throw InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('future', $exception->getMessage());
        }

        /** DP >= grand_total must be rejected. */
        try {
            $this->service->createLaundryOrder($company, $actor, [
                'branch_id' => $branch->getKey(),
                'contact_id' => $contact->getKey(),
                'items' => [['product_variant_id' => $kgVariant->getKey(), 'qty' => '2.00']],
                'estimated_ready_at' => now()->addDay(),
                'payment_option' => LaundryIntakeService::PAYMENT_PARTIAL_DP,
                'payment_method' => PaymentMethod::Cash->value,
                'dp_amount' => '16000.0000',
            ]);
            $this->fail('Expected full DP amount to throw InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('less than the order grand total', $exception->getMessage());
        }
    }

    /**
     * Ensure cross-tenant contact_id, product_variant_id, and missing laundry module are rejected.
     */
    public function test_enforces_cross_tenant_isolation_and_active_laundry_module(): void
    {
        [$companyA, $actorA, $branchA, $contactA, $kgVariantA] = $this->createLaundryTenant('laundry-a');
        [$companyB, , , $contactB, $kgVariantB] = $this->createLaundryTenant('laundry-b');

        /** Foreign contact_id rejected. */
        try {
            $this->service->createLaundryOrder($companyA, $actorA, [
                'branch_id' => $branchA->getKey(),
                'contact_id' => $contactB->getKey(),
                'items' => [['product_variant_id' => $kgVariantA->getKey(), 'qty' => '2.00']],
                'estimated_ready_at' => now()->addDay(),
            ]);
            $this->fail('Expected foreign contact_id to throw InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('does not belong', $exception->getMessage());
        }

        /** Foreign product_variant_id rejected. */
        try {
            $this->service->createLaundryOrder($companyA, $actorA, [
                'branch_id' => $branchA->getKey(),
                'contact_id' => $contactA->getKey(),
                'items' => [['product_variant_id' => $kgVariantB->getKey(), 'qty' => '2.00']],
                'estimated_ready_at' => now()->addDay(),
            ]);
            $this->fail('Expected foreign product_variant_id to throw DomainException.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('does not belong', $exception->getMessage());
        }

        /** Company without laundry module rejected. */
        $noLaundryCompany = Company::factory()->create([
            'name' => 'Retail Only',
            'slug' => 'retail-only',
            'business_type' => 'retail',
            'is_active' => true,
        ]);

        $this->expectException(DomainException::class);
        $this->service->createLaundryOrder($noLaundryCompany, $actorA, [
            'branch_id' => $branchA->getKey(),
            'contact_id' => $contactA->getKey(),
            'items' => [['product_variant_id' => $kgVariantA->getKey(), 'qty' => '2.00']],
            'estimated_ready_at' => now()->addDay(),
        ]);
    }

    /**
     * Provision a tenant company with ONLY the laundry module (no POS) plus optional accounting, branch, contact, and variants.
     *
     * @return array{0: Company, 1: User, 2: Branch, 3: Contact, 4: ProductVariant, 5: ProductVariant}
     */
    private function createLaundryTenant(string $slug, bool $withAccounting = false): array
    {
        $user = User::factory()->create();
        $company = Company::factory()->create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'business_type' => 'laundry',
            'is_active' => true,
        ]);
        $company->users()->attach($user->getKey(), ['is_owner' => true]);

        $moduleSlugs = $withAccounting ? ['laundry', 'accounting'] : ['laundry'];
        $moduleIds = SaasModule::query()->whereIn('slug', $moduleSlugs)->pluck('id')->all();

        app(ActivateCompanyModulesAction::class)->execute(
            company: $company,
            moduleIds: $moduleIds,
            expiresAt: now()->addMonth(),
            status: CompanyModuleStatus::Active,
        );

        app(LaundryOperationsService::class)->seedDefaultStages($company);

        if ($withAccounting) {
            app(SeedDefaultAccountsAction::class)->execute($company);
        }

        $branch = Branch::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => 'MAIN',
            'name' => 'Outlet Pusat',
            'is_main' => true,
        ]);

        $contact = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => 'CUST-01',
            'name' => 'Rina Pelanggan',
            'phone' => '081234567890',
            'is_customer' => true,
        ]);

        $kgProduct = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'name' => 'Cuci Komplit Kiloan',
            'slug' => 'cuci-komplit-'.$company->getKey(),
            'type' => ProductType::Service,
            'track_stock' => false,
            'show_on_web' => true,
        ]);

        $kgVariant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_id' => $kgProduct->getKey(),
            'name' => 'Reguler',
            'sku' => 'LND-KG-'.$company->getKey(),
            'unit' => ProductUnit::Kg,
            'cost_price' => '2000.0000',
            'selling_price' => '8000.0000',
            'is_active' => true,
        ]);

        $pcsProduct = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'name' => 'Cuci Bedcover',
            'slug' => 'cuci-bedcover-'.$company->getKey(),
            'type' => ProductType::Service,
            'track_stock' => false,
            'show_on_web' => true,
        ]);

        $pcsVariant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_id' => $pcsProduct->getKey(),
            'name' => 'King Size',
            'sku' => 'LND-PCS-'.$company->getKey(),
            'unit' => ProductUnit::Pcs,
            'cost_price' => '10000.0000',
            'selling_price' => '35000.0000',
            'is_active' => true,
        ]);

        return [$company, $user, $branch, $contact, $kgVariant, $pcsVariant];
    }
}

