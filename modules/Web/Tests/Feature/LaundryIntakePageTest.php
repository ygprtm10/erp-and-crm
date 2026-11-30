<?php

declare(strict_types=1);

namespace Modules\Web\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Core\Enums\ProductType;
use Modules\Core\Enums\ProductUnit;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Product;
use Modules\Core\Models\ProductVariant;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Models\SaasModule;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Models\Order;
use Modules\Web\Filament\Pages\LaundryIntakePage;
use Modules\Web\Filament\Pages\LaundryOperationsPage;
use Modules\Web\Livewire\PublicOrderPaymentPage;
use Modules\Web\Services\LaundryIntakeService;
use Modules\Web\Services\LaundryOperationsService;
use Tests\TestCase;

/**
 * Feature tests verifying LaundryIntakePage ("Terima Cucian"), inline customer add, module independence, and 403 gating.
 */
class LaundryIntakePageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Filament tenant context after each test.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);

        parent::tearDown();
    }

    /**
     * Ensure Kilat Laundry can open Terima Cucian (200), add inline customer, create pay-later and DP orders, and reach valid /pay links.
     */
    public function test_kilat_laundry_creates_pay_later_and_dp_orders_with_inline_customer_and_valid_public_pay_link(): void
    {
        $this->seed(DatabaseSeeder::class);

        $laundryOwner = User::query()->where('email', 'laundry@test.com')->firstOrFail();
        $kilatLaundry = Company::query()->where('slug', 'kilat-laundry')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $kilatLaundry->getKey())->where('is_main', true)->firstOrFail();
        $kgVariant = ProductVariant::query()->withoutGlobalScope('company')->where('company_id', $kilatLaundry->getKey())->where('sku', 'LND-CUCI-KOMPLIT')->firstOrFail();

        $this->actingAs($laundryOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($kilatLaundry, isQuiet: true);

        /** Assert HTTP 200 route access for Kilat Laundry. */
        $this->get(LaundryIntakePage::getUrl(['tenant' => $kilatLaundry]))
            ->assertOk()
            ->assertSee('Terima Cucian');

        /** Step 1: Add a quick inline customer from the contact_id select and submit a Pay Later order (2.50 kg = Rp 20.000). */
        $page = Livewire::test(LaundryIntakePage::class)
            ->callAction(TestAction::make('createOption')->schemaComponent('contact_id'), data: [
                'name' => 'Pelanggan Baru Konter',
                'phone' => '081377779999',
            ])
            ->assertHasNoActionErrors();

        $createdCustomer = Contact::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kilatLaundry->getKey())
            ->where('phone', '081377779999')
            ->firstOrFail();

        $page->fillForm([
            'branch_id' => $branch->getKey(),
            'contact_id' => $createdCustomer->getKey(),
            'items' => [
                [
                    'product_variant_id' => $kgVariant->getKey(),
                    'qty' => '2.50',
                    'notes' => 'Pewangi sakura',
                ],
            ],
            'estimated_ready_at' => now()->addDays(2)->format('Y-m-d H:i:s'),
            'rack_location' => 'RAK-B1',
            'notes' => 'Baju kerja jangan disetrika terlalu panas',
            'payment_option' => LaundryIntakeService::PAYMENT_PAY_LATER,
        ])
            ->call('submitIntake')
            ->assertHasNoFormErrors();

        $payLaterOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kilatLaundry->getKey())
            ->where('channel', OrderChannel::Laundry->value)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(OrderStatus::Processing, $payLaterOrder->order_status);
        $this->assertSame(PaymentStatus::Unpaid, $payLaterOrder->payment_status);
        $this->assertSame('20000.0000', $payLaterOrder->grand_total);
        $this->assertSame($createdCustomer->getKey(), $payLaterOrder->contact_id);

        $expectedPayUrl = PublicOrderPaymentPage::getUrl([
            'companySlug' => $kilatLaundry->slug,
            'orderNumber' => $payLaterOrder->order_number,
        ], panel: 'pay');

        $page->assertSee($payLaterOrder->order_number)
            ->assertSee($expectedPayUrl)
            ->assertSee('Lihat di Antrean Laundry')
            ->assertSee('Input Cucian Baru');

        /** Step 2: Create a second order with Partial DP (5.00 kg = Rp 40.000, DP = Rp 15.000). */
        $page->call('startNewIntake')
            ->fillForm([
                'branch_id' => $branch->getKey(),
                'contact_id' => $createdCustomer->getKey(),
                'items' => [
                    [
                        'product_variant_id' => $kgVariant->getKey(),
                        'qty' => '5.00',
                        'notes' => 'Sprei & selimut',
                    ],
                ],
                'estimated_ready_at' => now()->addDays(3)->format('Y-m-d H:i:s'),
                'payment_option' => LaundryIntakeService::PAYMENT_PARTIAL_DP,
                'payment_channel_choice' => 'cash',
                'dp_amount' => '15000',
            ])
            ->call('submitIntake')
            ->assertHasNoFormErrors();

        $dpOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kilatLaundry->getKey())
            ->where('channel', OrderChannel::Laundry->value)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(OrderStatus::Processing, $dpOrder->order_status);
        $this->assertSame(PaymentStatus::Partial, $dpOrder->payment_status);
        $this->assertSame('40000.0000', $dpOrder->grand_total);

        /** Verify both newly created orders appear on the LaundryOperationsPage queue board. */
        Livewire::test(LaundryOperationsPage::class)
            ->assertSee($payLaterOrder->order_number)
            ->assertSee($dpOrder->order_number);

        /** Verify guest access to /pay/kilat-laundry/{orderNumber} returns 200 without login. */
        $this->flushSession();
        Filament::setTenant(null, isQuiet: true);

        $this->get('/pay/kilat-laundry/'.$payLaterOrder->order_number)
            ->assertOk()
            ->assertSee($payLaterOrder->order_number);

        $this->get('/pay/kilat-laundry/'.$dpOrder->order_number)
            ->assertOk()
            ->assertSee($dpOrder->order_number)
            ->assertSee('Rp 25.000');
    }

    /**
     * Ensure a tenant with ONLY the laundry module (no pos module) can access Terima Cucian (200) and create orders.
     */
    public function test_laundry_only_tenant_without_pos_module_can_access_intake_page_and_create_order(): void
    {
        $this->seed(DatabaseSeeder::class);

        $owner = User::factory()->create();
        $laundryOnlyCompany = Company::factory()->create([
            'name' => 'Bersih Express',
            'slug' => 'bersih-express',
            'business_type' => 'laundry',
            'is_active' => true,
        ]);
        $laundryOnlyCompany->users()->attach($owner->getKey(), ['is_owner' => true]);

        $laundryModuleId = SaasModule::query()->where('slug', 'laundry')->value('id');
        app(ActivateCompanyModulesAction::class)->execute(
            company: $laundryOnlyCompany,
            moduleIds: [(int) $laundryModuleId],
            expiresAt: now()->addMonth(),
            status: CompanyModuleStatus::Active,
        );
        app(LaundryOperationsService::class)->seedDefaultStages($laundryOnlyCompany);

        $branch = Branch::query()->withoutGlobalScope('company')->create([
            'company_id' => $laundryOnlyCompany->getKey(),
            'code' => 'MAIN',
            'name' => 'Outlet Utama',
            'is_main' => true,
        ]);
        $contact = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $laundryOnlyCompany->getKey(),
            'code' => 'LND-01',
            'name' => 'Budi Santoso',
            'phone' => '081211112222',
            'is_customer' => true,
        ]);
        $product = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $laundryOnlyCompany->getKey(),
            'name' => 'Cuci Lipat',
            'slug' => 'cuci-lipat',
            'type' => ProductType::Service,
            'track_stock' => false,
            'show_on_web' => false,
        ]);
        $variant = ProductVariant::query()->withoutGlobalScope('company')->create([
            'company_id' => $laundryOnlyCompany->getKey(),
            'product_id' => $product->getKey(),
            'name' => 'Kiloan',
            'sku' => 'BRS-KG-01',
            'unit' => ProductUnit::Kg,
            'cost_price' => '2000.0000',
            'selling_price' => '7000.0000',
            'is_active' => true,
        ]);

        $this->assertTrue($laundryOnlyCompany->hasActiveModule('laundry'));
        $this->assertFalse($laundryOnlyCompany->hasActiveModule('pos'));

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($laundryOnlyCompany, isQuiet: true);

        $this->get(LaundryIntakePage::getUrl(['tenant' => $laundryOnlyCompany]))
            ->assertOk()
            ->assertSee('Terima Cucian');

        Livewire::test(LaundryIntakePage::class)
            ->fillForm([
                'branch_id' => $branch->getKey(),
                'contact_id' => $contact->getKey(),
                'items' => [
                    [
                        'product_variant_id' => $variant->getKey(),
                        'qty' => '3.25',
                    ],
                ],
                'estimated_ready_at' => now()->addDays(2)->format('Y-m-d H:i:s'),
                'payment_option' => LaundryIntakeService::PAYMENT_FULL_NOW,
                'payment_channel_choice' => 'cash',
            ])
            ->call('submitIntake')
            ->assertHasNoFormErrors();

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $laundryOnlyCompany->getKey())
            ->where('channel', OrderChannel::Laundry->value)
            ->firstOrFail();

        $this->assertSame(OrderStatus::Processing, $order->order_status);
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame('22750.0000', $order->grand_total);
    }

    /**
     * Ensure tenants without the laundry module (Toko Maju and Kost Harmoni) receive 403 Forbidden.
     */
    public function test_tenants_without_laundry_module_receive_forbidden(): void
    {
        $this->seed(DatabaseSeeder::class);

        $targets = [
            ['email' => 'owner@test.com', 'slug' => 'toko-maju'],
            ['email' => 'kost@test.com', 'slug' => 'kost-harmoni'],
        ];

        foreach ($targets as $target) {
            $user = User::query()->where('email', $target['email'])->firstOrFail();
            $company = Company::query()->where('slug', $target['slug'])->firstOrFail();

            $this->actingAs($user);
            Filament::setCurrentPanel(Filament::getPanel('app'));
            Filament::setTenant($company, isQuiet: true);

            $this->assertFalse(LaundryIntakePage::canAccess());
            $this->get(LaundryIntakePage::getUrl(['tenant' => $company]))->assertForbidden();

            $this->flushSession();
        }
    }
}

