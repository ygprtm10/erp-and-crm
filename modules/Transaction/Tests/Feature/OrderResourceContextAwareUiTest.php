<?php

declare(strict_types=1);

namespace Modules\Transaction\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Filament\Resources\OrderResource;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\CreateOrder;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\ListOrders;
use Modules\Transaction\Filament\Resources\OrderResource\Pages\ViewOrder;
use Modules\Transaction\Filament\Resources\PaymentVerificationResource;
use Modules\Transaction\Models\Order;
use Tests\TestCase;

/**
 * Feature tests verifying uniform Kledo-style OrderResource UI across Elite (with POS & BYOG) and Pro (manual-only) tenants.
 */
class OrderResourceContextAwareUiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Filament tenant context after each test case.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);

        parent::tearDown();
    }

    /**
     * Ensure Rusunawa Sejahtera (Elite: POS + BYOG) sees uniform Tagihan Penjualan UI, decimal kg support, /pay link, and Midtrans BYOG action.
     */
    public function test_elite_tenant_sees_uniform_kledo_sales_invoice_ui_with_pos_shift_and_byog_actions(): void
    {
        /** Arrange seeded Rusunawa Sejahtera tenant with unpaid room rent, decimal laundry, and settled warung POS order. */
        $this->seed(DatabaseSeeder::class);

        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();

        $rentInvoice = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->where('order_number', 'INV-RSN-001')
            ->firstOrFail();

        $laundryInvoice = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->where('order_number', 'INV-RSN-002')
            ->firstOrFail();

        $posOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $rusunawa->getKey())
            ->where('order_number', 'POS-RSN-001')
            ->firstOrFail();

        $this->actingAs($rusunawaOwner)
            ->get('/app/'.$rusunawa->slug.'/orders')
            ->assertOk()
            ->assertSee('Tagihan Penjualan');

        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($rusunawa, isQuiet: true);

        $this->assertSame('Penjualan', OrderResource::getNavigationGroup());
        $this->assertSame('Tagihan Penjualan', OrderResource::getNavigationLabel());
        $this->assertSame('Penjualan', PaymentVerificationResource::getNavigationGroup());

        $listTest = Livewire::test(ListOrders::class)
            ->assertCanSeeTableRecords([$rentInvoice, $laundryInvoice, $posOrder])
            ->assertTableColumnVisible('pos_shift_id');

        $channelFilterOptions = $listTest->instance()->getTable()->getFilter('channel')->getOptions();
        $this->assertSame(
            ['invoice' => 'Tagihan Penjualan', 'pos' => 'Kasir POS'],
            $channelFilterOptions,
        );

        /** Assert ViewOrder exposes copyPaymentLink (/pay/rusunawa-sejahtera/INV-RSN-001), recordPayment, and createMidtransPayment. */
        $viewTest = Livewire::test(ViewOrder::class, ['record' => $rentInvoice->getKey()])
            ->assertActionVisible('copyPaymentLink')
            ->assertActionVisible('recordPayment')
            ->assertActionVisible('createMidtransPayment')
            ->mountAction('copyPaymentLink')
            ->assertActionMounted('copyPaymentLink');

        $payLinkHtml = $viewTest->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('/pay/rusunawa-sejahtera/INV-RSN-001', $payLinkHtml);
    }

    /**
     * Ensure CV Mandiri Jasa (Pro, manual_only, without POS) hides POS shift column and BYOG action while creating invoices cleanly.
     */
    public function test_pro_manual_only_tenant_hides_pos_shift_and_byog_while_creating_and_settling_invoices(): void
    {
        /** Arrange seeded CV Mandiri Jasa tenant (Pro without POS, manual_only). */
        $this->seed(DatabaseSeeder::class);

        $jasaOwner = User::query()->where('email', 'jasa@test.com')->firstOrFail();
        $cvMandiri = Company::query()->where('slug', 'cv-mandiri-jasa')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $cvMandiri->getKey())->firstOrFail();
        $contact = Contact::query()->withoutGlobalScope('company')->where('company_id', $cvMandiri->getKey())->where('code', 'CUST-001')->firstOrFail();
        $variant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $cvMandiri->getKey())->where('sku', 'JASA-IT-MTN')->firstOrFail();

        $this->actingAs($jasaOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($cvMandiri, isQuiet: true);

        $listTest = Livewire::test(ListOrders::class)
            ->assertTableColumnHidden('pos_shift_id');

        $this->assertSame(
            ['invoice' => 'Tagihan Penjualan'],
            $listTest->instance()->getTable()->getFilter('channel')->getOptions(),
        );

        /** Act: Create a new invoice order via CreateOrder without any pos_shift_id. */
        Livewire::test(CreateOrder::class)
            ->assertFormSet([
                'branch_id' => $branch->getKey(),
                'channel' => OrderChannel::Invoice->value,
            ])
            ->fillForm([
                'branch_id' => $branch->getKey(),
                'contact_id' => $contact->getKey(),
                'channel' => OrderChannel::Invoice->value,
                'notes' => 'Tagihan pemeliharaan IT bulanan',
                'items' => [
                    [
                        'product_variant_id' => $variant->getKey(),
                        'qty' => '1.00',
                        'notes' => 'Periode bulan berjalan',
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $createdInvoice = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $cvMandiri->getKey())
            ->where('notes', 'Tagihan pemeliharaan IT bulanan')
            ->firstOrFail();

        $this->assertSame(OrderChannel::Invoice, $createdInvoice->channel);
        $this->assertNull($createdInvoice->pos_shift_id);
        $this->assertSame('1250000.0000', $createdInvoice->grand_total);

        /** Assert ViewOrder exposes copyPaymentLink and recordPayment while hiding createMidtransPayment (manual_only). */
        Livewire::test(ViewOrder::class, ['record' => $createdInvoice->getKey()])
            ->assertActionVisible('copyPaymentLink')
            ->assertActionVisible('recordPayment')
            ->assertActionHidden('createMidtransPayment')
            ->callAction('recordPayment', data: [
                'payment_method' => PaymentMethod::Transfer->value,
                'amount' => '1250000.0000',
                'notes' => 'Pelunasan transfer bank',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(PaymentStatus::Paid, $createdInvoice->refresh()->payment_status);
    }
}
