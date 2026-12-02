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
use Modules\Transaction\Filament\Resources\OrderResource\Pages\CreateOrder;
use Modules\Transaction\Models\Order;
use Tests\TestCase;

/**
 * Feature tests verifying inline contact creation inside OrderResource for tenant-isolated billing.
 */
class OrderResourceInlineContactTest extends TestCase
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
     * Ensure CreateOrder inline contact creation binds the new contact strictly to Kost Harmoni and selects it immediately.
     */
    public function test_create_order_inline_contact_creation_binds_to_kost_harmoni_without_cross_tenant_leakage(): void
    {
        $this->seed(DatabaseSeeder::class);

        $kostOwner = User::query()->where('email', 'kost@test.com')->firstOrFail();
        $kostHarmoni = Company::query()->where('slug', 'kost-harmoni')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $branch = Branch::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->firstOrFail();

        $variant = ProductVariant::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->where('sku', 'KST-KAMAR-AC')
            ->firstOrFail();

        $this->actingAs($kostOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($kostHarmoni, isQuiet: true);

        $livewire = Livewire::test(CreateOrder::class)
            ->callFormComponentAction('contact_id', 'createOption', data: [
                'name' => 'Dimas Penghuni Baru',
                'phone' => '081398765432',
                'email' => 'dimas.kost@example.com',
                'notes' => 'Kamar B-202',
            ])
            ->assertHasNoFormErrors();

        $createdContact = Contact::query()
            ->withoutGlobalScope('company')
            ->where('name', 'Dimas Penghuni Baru')
            ->firstOrFail();

        $this->assertSame((int) $kostHarmoni->getKey(), (int) $createdContact->company_id);
        $this->assertNotSame((int) $tokoMaju->getKey(), (int) $createdContact->company_id);
        $this->assertSame('081398765432', $createdContact->phone);
        $this->assertSame('Kamar B-202', $createdContact->address);

        /** Assert the newly created contact was automatically selected in the form and persists into the Order. */
        $this->assertSame((string) $createdContact->getKey(), (string) $livewire->get('data.contact_id'));

        $livewire
            ->fillForm([
                'branch_id' => $branch->getKey(),
                'channel' => OrderChannel::Invoice->value,
                'due_date' => now()->addDays(7)->toDateString(),
                'items' => [
                    [
                        'product_variant_id' => $variant->getKey(),
                        'qty' => '1.00',
                        'notes' => 'Sewa bulan pertama',
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $createdOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->where('contact_id', $createdContact->getKey())
            ->firstOrFail();

        $this->assertSame('1500000.0000', (string) $createdOrder->grand_total);
    }
}
