<?php

declare(strict_types=1);

namespace Modules\Web\Tests\Unit;

use App\Models\Company;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Actions\SeedDefaultAccountsAction;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Models\SaasModule;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderLog;
use Modules\Transaction\Services\OrderPaymentService;
use Modules\Web\Data\PublicLaundryTrackingResult;
use Modules\Web\Models\LaundryStageTemplate;
use Modules\Web\Services\LaundryOperationsService;
use Tests\TestCase;

/**
 * Unit and integration tests verifying laundry stage templates, kiloan orders, pickup settlement, and PII-safe tracking.
 */
class LaundryOperationsServiceTest extends TestCase
{
    use RefreshDatabase;

    private LaundryOperationsService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SaasModuleSeeder::class);
        $this->service = app(LaundryOperationsService::class);
    }

    /**
     * Ensure seedDefaultStages idempotently provisions five canonical laundry workflow stages.
     */
    public function test_seed_default_stages_is_idempotent_and_marks_ready_as_final(): void
    {
        [$company] = $this->createLaundryCompany('laundry-stages');

        $firstRun = $this->service->seedDefaultStages($company);
        $secondRun = $this->service->seedDefaultStages($company);

        $this->assertCount(5, $firstRun);
        $this->assertCount(5, $secondRun);
        $this->assertSame(['RECEIVED', 'WASHING', 'DRYING', 'IRONING', 'READY'], $secondRun->pluck('code')->all());
        $this->assertTrue($secondRun->last()->is_final_stage);
        $this->assertSame(5, LaundryStageTemplate::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->count());
    }

    /**
     * Ensure decimal kiloan laundry order, stage transitions, unpaid pickup rejection, paid pickup, and Accounting journal work end-to-end.
     */
    public function test_laundry_lifecycle_from_decimal_creation_to_stage_progression_pickup_settlement_and_journal(): void
    {
        [$company, $branch, $contact, $variant] = $this->createLaundryCompany('laundry-flow', withAccounting: true);
        $this->service->seedDefaultStages($company);

        $estimatedReady = now()->addDays(2);

        /** 3.50 kg * 8,000.0000 = 28,000.0000 */
        $order = $this->service->createLaundryOrder(
            company: $company,
            branchId: (int) $branch->getKey(),
            contactId: (int) $contact->getKey(),
            items: [
                ['product_variant_id' => $variant->getKey(), 'qty' => '3.50', 'notes' => 'Baju kerja'],
            ],
            estimatedReadyAt: $estimatedReady,
            notes: 'Ambil sore',
            payNow: false,
        );

        $this->assertSame(OrderChannel::Laundry, $order->channel);
        $this->assertSame(OrderStatus::Pending, $order->order_status);
        $this->assertSame(PaymentStatus::Unpaid, $order->payment_status);
        $this->assertSame('3.50', $order->items->first()->qty);
        $this->assertSame('28000.0000', $order->grand_total);
        $this->assertSame('Diterima', $order->stages->first()->stage_name);

        /** Advance through Washing -> Ready with rack location. */
        $washingStage = $this->service->advanceLaundryStage($order, 'WASHING', null, null, 'Mesin 1');
        $this->assertSame('Proses Cuci', $washingStage->stage_name);
        $this->assertSame(OrderStatus::Cooking, $order->refresh()->order_status);
        $this->assertNotNull($order->stages()->withoutGlobalScope('company')->first()->completed_at);

        $readyStage = $this->service->advanceLaundryStage($order, 'READY', null, 'RAK-B3', 'Siap diambil');
        $this->assertSame('Siap Diambil', $readyStage->stage_name);
        $this->assertSame(OrderStatus::Served, $order->refresh()->order_status);
        $this->assertSame('RAK-B3', $order->rack_location);

        /** Record partial DP of 10,000.0000 first, then verify pickup without collection is rejected. */
        $cashAccount = Account::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->where('code', '1101')->first();
        app(OrderPaymentService::class)->recordManualPayment($order, PaymentMethod::Cash, '10000.0000', $cashAccount);
        $this->assertSame(PaymentStatus::Partial, $order->refresh()->payment_status);

        $rejectedUnpaidPickup = false;
        try {
            $this->service->markPickedUp($order, collectRemainingPayment: false);
        } catch (DomainException) {
            $rejectedUnpaidPickup = true;
        }
        $this->assertTrue($rejectedUnpaidPickup);

        /** Complete pickup while collecting the exact remaining 18,000.0000 via bcmath. */
        $completedOrder = $this->service->markPickedUp(
            order: $order,
            collectRemainingPayment: true,
            paymentMethod: PaymentMethod::Cash,
            paymentAccountId: $cashAccount?->getKey(),
        );

        $this->assertSame(PaymentStatus::Paid, $completedOrder->payment_status);
        $this->assertSame(OrderStatus::Completed, $completedOrder->order_status);
        $this->assertNotNull($completedOrder->picked_up_at);
        $this->assertTrue(OrderLog::query()->withoutGlobalScope('company')->where('order_id', $completedOrder->getKey())->where('event', 'laundry_picked_up')->exists());

        /** Verify OrderPaid dispatched and posted a balanced Accounting journal for 28,000.0000. */
        $journal = Journal::query()
            ->withoutGlobalScope('company')
            ->with(['items' => static fn ($query) => $query->withoutGlobalScope('company')])
            ->where('company_id', $company->getKey())
            ->where('reference_type', Order::class)
            ->where('reference_id', $completedOrder->getKey())
            ->first();

        $this->assertInstanceOf(Journal::class, $journal);
        $totalDebit = '0.0000';
        $totalCredit = '0.0000';
        foreach ($journal->items as $journalItem) {
            $totalDebit = bcadd($totalDebit, (string) $journalItem->debit, 4);
            $totalCredit = bcadd($totalCredit, (string) $journalItem->credit, 4);
        }
        $this->assertSame('28000.0000', $totalDebit);
        $this->assertSame($totalDebit, $totalCredit);
    }

    /**
     * Ensure public laundry tracking returns safe timeline DTO, verifies phone last 4 digits, and leaks zero PII.
     */
    public function test_track_public_laundry_order_returns_pii_free_dto_and_validates_phone_suffix(): void
    {
        [$company, $branch, $contact, $variant] = $this->createLaundryCompany('laundry-track');
        $this->service->seedDefaultStages($company);

        $order = $this->service->createLaundryOrder(
            company: $company,
            branchId: (int) $branch->getKey(),
            contactId: (int) $contact->getKey(),
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '2.00']],
            estimatedReadyAt: now()->addDay(),
            payNow: true,
            paymentMethod: PaymentMethod::Qris,
        );
        $this->service->advanceLaundryStage($order, 'WASHING', rackLocation: 'RAK-C1');

        $tracking = $this->service->trackPublicLaundryOrder('laundry-track', $order->order_number, '7890');

        $this->assertInstanceOf(PublicLaundryTrackingResult::class, $tracking);
        $this->assertSame($order->order_number, $tracking->orderNumber);
        $this->assertSame('RAK-C1', $tracking->rackLocation);
        $this->assertSame('Proses Cuci', $tracking->currentStageName);
        $this->assertSame(PaymentStatus::Paid, $tracking->paymentStatus);
        $this->assertCount(2, $tracking->stages);

        /** Ensure DTO never exposes customer phone, email, or address fields. */
        $serialized = json_encode($tracking, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('081234567890', $serialized);
        $this->assertStringNotContainsString('pelanggan@laundry.test', $serialized);
        $this->assertStringNotContainsString('Jl. Rahasia No. 99', $serialized);

        $this->expectException(ModelNotFoundException::class);
        $this->service->trackPublicLaundryOrder('laundry-track', $order->order_number, '9999');
    }

    /**
     * Provision a company with active laundry module, branch, customer contact, and kiloan service variant.
     *
     * @return array{0: Company, 1: Branch, 2: Contact, 3: ProductVariant}
     */
    private function createLaundryCompany(string $slug, bool $withAccounting = false): array
    {
        $company = Company::factory()->create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'business_type' => 'laundry',
            'is_active' => true,
        ]);

        $moduleSlugs = $withAccounting ? ['laundry', 'accounting'] : ['laundry'];
        $moduleIds = SaasModule::query()->whereIn('slug', $moduleSlugs)->pluck('id')->all();

        app(ActivateCompanyModulesAction::class)->execute(
            company: $company,
            moduleIds: $moduleIds,
            expiresAt: now()->addMonth(),
            status: CompanyModuleStatus::Active,
        );

        if ($withAccounting) {
            app(SeedDefaultAccountsAction::class)->execute($company);
        }

        $branch = Branch::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => 'MAIN',
            'name' => 'Laundry Pusat',
            'is_main' => true,
        ]);

        $contact = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => 'LND-CUST-01',
            'name' => 'Sari Melati',
            'phone' => '081234567890',
            'email' => 'pelanggan@laundry.test',
            'address' => 'Jl. Rahasia No. 99',
            'is_customer' => true,
        ]);

        $product = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'name' => 'Cuci Komplit',
            'slug' => 'cuci-komplit-'.$company->getKey(),
            'type' => ProductType::Service,
            'track_stock' => false,
            'show_on_web' => true,
        ]);

        $variant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'product_id' => $product->getKey(),
            'name' => 'Per Kilo',
            'sku' => 'LND-KG-'.$company->getKey(),
            'unit' => ProductUnit::Kg,
            'cost_price' => '2000.0000',
            'selling_price' => '8000.0000',
            'is_active' => true,
        ]);

        return [$company, $branch, $contact, $variant];
    }
}
