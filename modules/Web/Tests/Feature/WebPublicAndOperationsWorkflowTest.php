<?php

declare(strict_types=1);

namespace Modules\Web\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\Journal;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ProductVariant;
use Modules\Transaction\Enums\KitchenStatus;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Models\Order;
use Modules\Web\Filament\Pages\KitchenDisplayPage;
use Modules\Web\Filament\Pages\LaundryOperationsPage;
use Modules\Web\Livewire\PublicLaundryTrackerPage;
use Modules\Web\Livewire\PublicQrOrderPage;
use Modules\Web\Livewire\PublicStorefrontPage;
use Tests\TestCase;

/**
 * End-to-end feature tests covering public storefront, QR table ordering to KDS, laundry board, and public tracking.
 */
class WebPublicAndOperationsWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure public storefront renders 200 for Kopi Nusantara, 404 for Toko Maju & PT Sinergi Karya, and submits web orders.
     */
    public function test_public_storefront_route_and_livewire_checkout_flow(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->get('/s/kopi-nusantara')
            ->assertOk()
            ->assertSee('Kopi Nusantara')
            ->assertSee('Biji Kopi Gayo Single Origin 250g');

        $this->get('/s/toko-maju')->assertNotFound();
        $this->get('/s/sinergi-karya')->assertNotFound();

        $kopiNusantara = Company::query()->where('slug', 'kopi-nusantara')->firstOrFail();
        $variant = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kopiNusantara->getKey())
            ->where('sku', 'KFE-GAYO-250')
            ->firstOrFail();

        $component = Livewire::test(PublicStorefrontPage::class, ['company' => $kopiNusantara])
            ->call('addToCart', $variant->getKey())
            ->set('customerName', 'Dewi Lestari')
            ->set('customerPhone', '081388887777')
            ->set('customerAddress', 'Jl. Merdeka No. 1')
            ->set('orderNotes', 'Kirim sore')
            ->call('submitOrder');

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kopiNusantara->getKey())
            ->where('channel', OrderChannel::Web->value)
            ->latest('id')
            ->first();

        $this->assertInstanceOf(Order::class, $order);
        $this->assertSame(OrderStatus::Pending, $order->order_status);
        $component->assertSee($order->order_number);
    }

    /**
     * Ensure QR order page submits queued orders directly to KitchenDisplayPage and KDS advances to served.
     */
    public function test_qr_order_submission_appears_in_kitchen_display_and_progresses_to_served(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->get('/qr/qr_demo_kopi_meja_01')
            ->assertOk()
            ->assertSee('MEJA-01')
            ->assertSee('Es Kopi Susu Gula Aren');

        $this->get('/qr/non_existent_token')->assertNotFound();

        $kopiNusantara = Company::query()->where('slug', 'kopi-nusantara')->firstOrFail();
        $cafeOwner = User::query()->where('email', 'cafe@test.com')->firstOrFail();
        $menuVariant = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kopiNusantara->getKey())
            ->where('sku', 'MENU-KOPI-SUSU')
            ->firstOrFail();

        $qrComponent = Livewire::test(PublicQrOrderPage::class, ['qrToken' => 'qr_demo_kopi_meja_01'])
            ->call('incrementItem', $menuVariant->getKey())
            ->set('cart.'.$menuVariant->getKey().'.notes', 'Less sugar')
            ->set('customerName', 'Rafi')
            ->call('submitTableOrder');

        $qrOrder = Order::query()
            ->withoutGlobalScope('company')
            ->with(['items' => static fn ($query) => $query->withoutGlobalScope('company')])
            ->where('company_id', $kopiNusantara->getKey())
            ->where('channel', OrderChannel::QrOrder->value)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(KitchenStatus::Queued, $qrOrder->items->first()->kitchen_status);
        $qrComponent->assertSee($qrOrder->order_number);

        /** Switch to tenant KitchenDisplayPage and progress the newly queued order to served. */
        $this->actingAs($cafeOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($kopiNusantara, isQuiet: true);

        $kdsComponent = Livewire::test(KitchenDisplayPage::class);
        $kdsComponent->assertSee($qrOrder->order_number);

        $orderItemId = (int) $qrOrder->items->first()->getKey();
        $kdsComponent->call('advanceItemStatus', $orderItemId, KitchenStatus::Cooking->value);
        $this->assertSame(OrderStatus::Cooking, $qrOrder->refresh()->order_status);

        $kdsComponent->call('advanceItemStatus', $orderItemId, KitchenStatus::Done->value);
        $this->assertSame(OrderStatus::Served, $qrOrder->refresh()->order_status);
    }

    /**
     * Ensure LaundryOperationsPage handles decimal creation, stage/rack updates, paid pickup, Accounting journal, and public tracking.
     */
    public function test_laundry_operations_page_workflow_accounting_journal_and_public_tracker(): void
    {
        $this->seed(DatabaseSeeder::class);

        $kilatLaundry = Company::query()->where('slug', 'kilat-laundry')->firstOrFail();
        $laundryOwner = User::query()->where('email', 'laundry@test.com')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $kilatLaundry->getKey())->where('is_main', true)->firstOrFail();
        $contact = Contact::query()->withoutGlobalScope('company')->where('company_id', $kilatLaundry->getKey())->where('is_customer', true)->firstOrFail();
        $laundryVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $kilatLaundry->getKey())->where('sku', 'LND-CUCI-KOMPLIT')->firstOrFail();
        $cashAccount = Account::query()->withoutGlobalScope('company')->where('company_id', $kilatLaundry->getKey())->where('code', '1101')->firstOrFail();

        $this->actingAs($laundryOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($kilatLaundry, isQuiet: true);

        $page = Livewire::test(LaundryOperationsPage::class);

        $page->callAction('createLaundryOrder', data: [
            'contact_id' => $contact->getKey(),
            'branch_id' => $branch->getKey(),
            'product_variant_id' => $laundryVariant->getKey(),
            'qty' => '3.50',
            'estimated_ready_at' => now()->addDays(2)->format('Y-m-d H:i:s'),
            'notes' => 'Laundry feature test',
            'pay_now' => false,
        ])->assertHasNoActionErrors();

        $laundryOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kilatLaundry->getKey())
            ->where('channel', OrderChannel::Laundry->value)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('28000.0000', $laundryOrder->grand_total);

        $page->callAction('advanceStage', data: [
            'stage_name' => 'Siap Diambil',
            'rack_location' => 'RAK-D9',
            'notes' => 'Sudah wangi dan rapi',
        ], arguments: [
            'orderId' => $laundryOrder->getKey(),
        ])->assertHasNoActionErrors();

        $this->assertSame('RAK-D9', $laundryOrder->refresh()->rack_location);
        $this->assertSame(OrderStatus::Served, $laundryOrder->order_status);

        /** Verify public tracker route before pickup displays timeline & rack without leaking PII. */
        $this->get('/track/kilat-laundry/'.$laundryOrder->order_number)
            ->assertOk()
            ->assertSee($laundryOrder->order_number)
            ->assertSee('RAK-D9')
            ->assertSee('Siap Diambil');

        $this->get('/track/toko-maju')->assertNotFound();
        $this->get('/track/gym-sehat')->assertNotFound();

        Livewire::test(PublicLaundryTrackerPage::class, [
            'company' => $kilatLaundry,
            'orderNumber' => $laundryOrder->order_number,
        ])
            ->assertSee($laundryOrder->order_number)
            ->assertSee('RAK-D9')
            ->assertDontSee('dewi.laundry@example.com');

        /** Collect remaining balance and mark laundry order picked up via Filament page action. */
        $page->callAction('markPickedUp', data: [
            'collect_remaining_payment' => true,
            'payment_method' => PaymentMethod::Cash->value,
            'payment_account_id' => $cashAccount->getKey(),
        ], arguments: [
            'orderId' => $laundryOrder->getKey(),
        ])->assertHasNoActionErrors();

        $laundryOrder->refresh();
        $this->assertSame(OrderStatus::Completed, $laundryOrder->order_status);
        $this->assertSame(PaymentStatus::Paid, $laundryOrder->payment_status);
        $this->assertNotNull($laundryOrder->picked_up_at);

        /** Verify Accounting automatically posted a balanced revenue journal for the settled laundry order. */
        $journal = Journal::query()
            ->withoutGlobalScope('company')
            ->with(['items' => static fn ($query) => $query->withoutGlobalScope('company')])
            ->where('company_id', $kilatLaundry->getKey())
            ->where('reference_type', Order::class)
            ->where('reference_id', $laundryOrder->getKey())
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
}
