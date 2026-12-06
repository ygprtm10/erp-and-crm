<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Filament\Auth\Notifications\VerifyEmail;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Modules\Accounting\Enums\ExpenseStatus;
use Modules\Accounting\Filament\Pages\CashBankPage;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Services\ExpenseService;
use Modules\Core\Enums\ProductType;
use Modules\Core\Filament\Resources\InventoryStockResource;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Product;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Enums\CompanyRole;
use Modules\Platform\Enums\PaymentGatewayMode;
use Modules\Platform\Filament\Pages\Auth\RegisterUserPage;
use Modules\Platform\Filament\Pages\Tenancy\RegisterCompanyPage;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\CompanySetting;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Models\Order;
use Tests\TestCase;

/**
 * Feature tests verifying end-to-end self-service user registration, email verification, and automatic tenant provisioning.
 */
class SelfServiceRegistrationAndProvisioningTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Carbon test clock after each test case.
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Ensure guests register, verify email before creating a company, and receive full 14-day Elite trial provisioning.
     */
    public function test_guest_registers_verifies_email_and_auto_provisions_first_company_with_14_day_trial(): void
    {
        /** Arrange fixed timestamp, fake notifications, and seeded module catalog. */
        Carbon::setTestNow(Carbon::parse('2026-12-06 10:00:00'));
        Notification::fake();
        $this->seed(SaasModuleSeeder::class);

        /** 1. Guest accesses /app/register (200 OK) and submits the registration form. */
        $this->get('/app/register')->assertOk();

        Filament::setCurrentPanel(Filament::getPanel('app'));

        Livewire::test(RegisterUserPage::class)
            ->fillForm([
                'name' => 'Budi Pemilik Baru',
                'email' => 'budi.baru@example.com',
                'password' => 'SecretPass123!',
                'passwordConfirmation' => 'SecretPass123!',
            ])
            ->call('register')
            ->assertHasNoFormErrors();

        /** Assert newly created user is unverified and received the Filament verification notification. */
        $user = User::query()->where('email', 'budi.baru@example.com')->firstOrFail();
        $this->assertNull($user->email_verified_at);
        Notification::assertSentTo($user, VerifyEmail::class);

        /** Assert unverified user is blocked from accessing RegisterCompanyPage and redirected to verification prompt. */
        $this->actingAs($user)
            ->get('/app/new')
            ->assertRedirect('/app/email-verification/prompt');

        /** 2. Verify email and open RegisterCompanyPage to create "Toko Berkah Mandiri". */
        $user->markEmailAsVerified();

        $this->actingAs($user)
            ->get('/app/new')
            ->assertOk();

        Livewire::actingAs($user)
            ->test(RegisterCompanyPage::class)
            ->fillForm([
                'name' => 'Toko Berkah Mandiri',
                'phone' => '081234567890',
                'address' => 'Jl. Merdeka No. 10, Bandung',
                'timezone' => 'Asia/Jakarta',
            ])
            ->call('register')
            ->assertHasNoFormErrors()
            ->assertRedirect('/app/toko-berkah-mandiri');

        /** 3. Verify complete auto-provisioning: company, Owner role, Pusat branch, settings, COA, and 14-day trial modules. */
        $company = Company::query()->where('slug', 'toko-berkah-mandiri')->firstOrFail();
        $this->assertSame('Toko Berkah Mandiri', $company->name);
        $this->assertSame(CompanyRole::Owner, $user->roleForCompany($company));
        $this->assertSame('2026-12-20 10:00:00', $company->trial_ends_at?->format('Y-m-d H:i:s'));

        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->firstOrFail();
        $this->assertSame('Pusat', $branch->name);
        $this->assertTrue($branch->is_main);

        $settings = CompanySetting::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->firstOrFail();
        $this->assertSame('Asia/Jakarta', $settings->timezone);
        $this->assertSame('081234567890', $settings->phone);
        $this->assertSame('Jl. Merdeka No. 10, Bandung', $settings->address);
        $this->assertSame(PaymentGatewayMode::ManualOnly, $settings->payment_gateway_mode);

        $accounts = Account::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->get();
        $this->assertCount(20, $accounts);
        $this->assertGreaterThanOrEqual(2, $accounts->where('is_cash_bank', true)->count());

        $trialEntitlements = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->with('module')
            ->get();

        $this->assertCount(3, $trialEntitlements);
        foreach ($trialEntitlements as $entitlement) {
            $this->assertTrue($entitlement->is_trial);
            $this->assertTrue($entitlement->is_active);
            $this->assertSame(CompanyModuleStatus::Trial, $entitlement->status);
            $this->assertSame('2026-12-20 10:00:00', $entitlement->expires_at?->format('Y-m-d H:i:s'));
        }

        $this->assertTrue($company->hasActiveModule('accounting'));
        $this->assertTrue($company->hasActiveModule('inventory'));
        $this->assertTrue($company->hasActiveModule('pos'));

        /** 4. Verify immediate operational access across Dashboard, CashBankPage, InventoryStockResource, and POS. */
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($company, isQuiet: true);

        $this->get('/app/'.$company->slug)->assertOk();
        $this->get(CashBankPage::getUrl(['tenant' => $company]))->assertOk();
        $this->get(InventoryStockResource::getUrl('index', ['tenant' => $company]))->assertOk();
        $this->get('/pos/'.$company->slug)->assertOk();

        /** 5. Verify new owner can immediately create an Order and pay an Expense using provisioned branch & COA. */
        $customer = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => 'CUST-NEW-001',
            'name' => 'Pelanggan Pertama',
            'is_customer' => true,
        ]);

        $product = Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'name' => 'Produk Perdana',
            'slug' => 'produk-perdana',
            'type' => ProductType::Goods,
            'track_stock' => true,
        ]);

        $order = Order::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'branch_id' => $branch->getKey(),
            'contact_id' => $customer->getKey(),
            'order_number' => 'INV-NEW-001',
            'channel' => OrderChannel::Invoice,
            'order_status' => OrderStatus::Pending,
            'payment_status' => PaymentStatus::Unpaid,
            'subtotal' => '100000.0000',
            'discount_total' => '0.0000',
            'tax_total' => '0.0000',
            'grand_total' => '100000.0000',
        ]);

        $this->assertNotNull($product->getKey());
        $this->assertSame('100000.0000', (string) $order->grand_total);

        $expenseAccount = $accounts->firstWhere('code', '6102');
        $cashAccount = $accounts->firstWhere('code', '1101');
        $expenseService = app(ExpenseService::class);
        $expense = $expenseService->recordExpense(
            company: $company,
            expenseAccount: $expenseAccount,
            amount: '50000.0000',
            expenseDate: now()->toDateString(),
            branch: $branch,
            notes: 'Pembelian ATK perdana',
        );
        $paidExpense = $expenseService->payExpense($expense, $cashAccount);

        $this->assertSame(ExpenseStatus::Paid, $paidExpense->status);
    }
}

