<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Accounting\Enums\JournalStatus;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Core\Models\Branch;
use Modules\Core\Models\InventoryStock;
use Modules\Core\Models\ProductVariant;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Filament\Resources\OrderResource;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\ListOrders;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\ViewOrder;
use Modules\Transaction\Filament\Resources\OrderResource\RelationManagers\OrderPaymentsRelationManager;
use Modules\Transaction\Filament\Resources\PaymentVerificationResource;
use Modules\Transaction\Filament\Resources\PaymentVerificationResource\Pages\ListPaymentVerifications;
use Modules\Transaction\Filament\Resources\PaymentVerificationResource\Pages\ViewPaymentVerification;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Services\OrderCreationService;
use Modules\Transaction\Services\OrderPaymentService;
use Tests\TestCase;

/**
 * Feature tests covering PaymentVerificationResource, navigation badges, Order pay links, and tenant isolation.
 */
class PaymentVerificationFlowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure approving a manual payment proof updates navigation badge, settles order, deducts stock, and posts a balanced journal.
     */
    public function test_payment_verification_approve_settles_order_stock_and_balanced_journal(): void
    {
        /** Arrange seeded Toko Maju (manual_only, inventory + accounting active) and fake proof storage. */
        $this->seed(DatabaseSeeder::class);
        Storage::fake('public');

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('sku', 'KOPI-ARB-250')->firstOrFail();

        $stockBefore = InventoryStock::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('product_variant_id', $variant->getKey())
            ->value('quantity');
        $journalCountBefore = Journal::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->count();

        $bankAccount1102 = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('code', '1102')
            ->firstOrFail();

        $manualMethod = CompanyBankAccount::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'type' => ManualPaymentMethodType::BankTransfer,
            'label' => 'BCA Operasional Verify',
            'bank_name' => 'BCA',
            'account_number' => '8001234567',
            'account_holder' => 'Toko Maju',
            'accounting_account_id' => $bankAccount1102->getKey(),
            'is_active' => true,
            'is_primary' => true,
        ]);

        $order = app(OrderCreationService::class)->createOrder(
            company: $tokoMaju,
            branch: $branch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '2']],
            initialStatus: OrderStatus::Pending,
        );

        Storage::disk('public')->put('payment-proofs/verify-001.jpg', 'fake-image-bytes');

        $payment = app(OrderPaymentService::class)->submitManualPaymentProof(
            order: $order,
            manualPaymentMethodId: (int) $manualMethod->getKey(),
            amount: (string) $order->grand_total,
            proofImagePath: 'payment-proofs/verify-001.jpg',
            senderName: 'Dewi Pembeli',
            senderNote: 'Transfer BCA mobile',
        );

        /** Act: Authenticate as Toko Maju owner, inspect navigation badge, and approve via PaymentVerificationResource. */
        $this->actingAs($owner1);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        $this->assertSame('1', PaymentVerificationResource::getNavigationBadge());
        $this->get(PaymentVerificationResource::getUrl('index', ['tenant' => $tokoMaju]))->assertOk();

        Livewire::test(ListPaymentVerifications::class)
            ->assertCanSeeTableRecords([$payment])
            ->callAction(TestAction::make('approvePayment')->table($payment), data: [
                'account_id' => $bankAccount1102->getKey(),
            ])
            ->assertHasNoActionErrors();

        /** Assert payment settled, badge cleared, stock deducted by 2, and balanced journal posted. */
        $payment->refresh();
        $order->refresh();

        $this->assertSame(PaymentTransactionStatus::Paid, $payment->status);
        $this->assertSame((int) $owner1->getKey(), (int) $payment->verified_by);
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertNull(PaymentVerificationResource::getNavigationBadge());

        $stockAfter = InventoryStock::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('product_variant_id', $variant->getKey())
            ->value('quantity');
        $this->assertSame(0, bccomp(bcsub((string) $stockBefore, '2.00', 2), (string) $stockAfter, 2));

        $journals = Journal::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->with('items.account')->get();
        $this->assertCount($journalCountBefore + 1, $journals);

        $revenueJournal = $journals->where('reference_type', Order::class)->where('reference_id', $order->getKey())->firstOrFail();
        $this->assertSame(JournalStatus::Posted, $revenueJournal->status);
        $this->assertTrue($revenueJournal->items->contains(fn ($item): bool => $item->account?->code === '1102' && bccomp((string) $item->debit, '150000.0000', 4) === 0));
    }

    /**
     * Ensure rejecting a manual proof keeps the order unpaid and enforces strict cross-tenant isolation.
     */
    public function test_payment_verification_reject_and_cross_tenant_isolation(): void
    {
        /** Arrange manual proof submissions on both Toko Maju and Rusunawa Sejahtera. */
        $this->seed(DatabaseSeeder::class);

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $tokoBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $tokoVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->where('sku', 'KOPI-ARB-250')->firstOrFail();

        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $rusunBranch = Branch::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();
        $rusunVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();

        $tokoMethod = CompanyBankAccount::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $rusunMethod = CompanyBankAccount::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();

        $tokoOrder = app(OrderCreationService::class)->createOrder(
            company: $tokoMaju,
            branch: $tokoBranch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $tokoVariant->getKey(), 'qty' => '1']],
            initialStatus: OrderStatus::Pending,
        );
        $tokoPayment = app(OrderPaymentService::class)->submitManualPaymentProof(
            order: $tokoOrder,
            manualPaymentMethodId: (int) $tokoMethod->getKey(),
            amount: (string) $tokoOrder->grand_total,
            proofImagePath: 'payment-proofs/toko-reject.jpg',
            senderName: 'Budi',
        );

        $rusunOrder = app(OrderCreationService::class)->createOrder(
            company: $rusunawa,
            branch: $rusunBranch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $rusunVariant->getKey(), 'qty' => '1']],
            initialStatus: OrderStatus::Pending,
        );
        $rusunPayment = app(OrderPaymentService::class)->submitManualPaymentProof(
            order: $rusunOrder,
            manualPaymentMethodId: (int) $rusunMethod->getKey(),
            amount: (string) $rusunOrder->grand_total,
            proofImagePath: 'payment-proofs/rusun-isolated.jpg',
            senderName: 'Andi Penghuni',
        );

        /** Act: Authenticate as Toko Maju owner and verify isolation + reject action. */
        $this->actingAs($owner1);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        Livewire::test(ListPaymentVerifications::class)
            ->assertCanSeeTableRecords([$tokoPayment])
            ->assertCanNotSeeTableRecords([$rusunPayment])
            ->callAction(TestAction::make('rejectPayment')->table($tokoPayment), data: [
                'rejection_reason' => 'Nominal transfer tidak sesuai tagihan.',
            ])
            ->assertHasNoActionErrors();

        $tokoPayment->refresh();
        $tokoOrder->refresh();

        $this->assertSame(PaymentTransactionStatus::Rejected, $tokoPayment->status);
        $this->assertSame('Nominal transfer tidak sesuai tagihan.', $tokoPayment->rejection_reason);
        $this->assertSame(PaymentStatus::Unpaid, $tokoOrder->payment_status);

        /** Assert cross-tenant ViewPaymentVerification URL is strictly blocked with 404. */
        $this->get(ViewPaymentVerification::getUrl(['tenant' => $tokoMaju, 'record' => $rusunPayment]))->assertNotFound();
    }

    /**
     * Ensure OrderResource exposes public pay link and OrderPaymentsRelationManager approves pending proofs.
     */
    public function test_order_resource_shows_pay_link_and_relation_manager_approves_proof(): void
    {
        /** Arrange an unpaid CV Mandiri Jasa (manual_only) invoice with an uploaded manual payment proof. */
        $this->seed(DatabaseSeeder::class);

        $jasaOwner = User::query()->where('email', 'jasa@test.com')->firstOrFail();
        $cvMandiri = Company::query()->where('slug', 'cv-mandiri-jasa')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $cvMandiri->getKey())->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $cvMandiri->getKey())->where('sku', 'JASA-IT-MTN')->firstOrFail();
        $bankMethod = CompanyBankAccount::query()->withoutGlobalScope('company')->where('company_id', $cvMandiri->getKey())->firstOrFail();

        $order = app(OrderCreationService::class)->createOrder(
            company: $cvMandiri,
            branch: $branch,
            channel: OrderChannel::Invoice,
            items: [['product_variant_id' => $variant->getKey(), 'qty' => '1']],
            initialStatus: OrderStatus::Pending,
        );

        $payment = app(OrderPaymentService::class)->submitManualPaymentProof(
            order: $order,
            manualPaymentMethodId: (int) $bankMethod->getKey(),
            amount: (string) $order->grand_total,
            proofImagePath: 'payment-proofs/order-rm-proof.jpg',
            senderName: 'Siti',
        );

        $this->actingAs($jasaOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($cvMandiri, isQuiet: true);

        /** Assert OrderResource hides Midtrans action on manual_only tenant and exposes Salin Link Bayar action. */
        $ordersComponent = Livewire::test(ListOrders::class)
            ->assertActionHidden(TestAction::make('createMidtransPayment')->table($order))
            ->assertActionVisible(TestAction::make('copyPaymentLink')->table($order))
            ->mountAction(TestAction::make('copyPaymentLink')->table($order))
            ->assertActionMounted(TestAction::make('copyPaymentLink')->table($order));

        $payLinkModalHtml = $ordersComponent->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('/pay/cv-mandiri-jasa/'.$order->order_number, $payLinkModalHtml);

        /** Assert OrderPaymentsRelationManager approves the waiting_verification row cleanly. */
        Livewire::test(OrderPaymentsRelationManager::class, [
            'ownerRecord' => $order,
            'pageClass' => ViewOrder::class,
        ])
            ->assertCanSeeTableRecords([$payment])
            ->callAction(TestAction::make('approvePayment')->table($payment))
            ->assertHasNoActionErrors();

        $this->assertSame(PaymentTransactionStatus::Paid, $payment->refresh()->status);
        $this->assertSame(PaymentStatus::Paid, $order->refresh()->payment_status);
    }
}

