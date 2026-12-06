<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Modules\Accounting\Filament\Pages\CashBankPage;
use Modules\Core\Enums\ProductType;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Product;
use Modules\Platform\Database\Seeders\SaasModuleSeeder;
use Modules\Platform\Enums\CompanyRole;
use Modules\Platform\Filament\Admin\Resources\CompanyResource\Pages\ListCompanies;
use Modules\Platform\Filament\Widgets\OnboardingChecklistWidget;
use Modules\Platform\Filament\Widgets\TrialStatusBannerWidget;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Services\CompanyProvisioningService;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Models\Order;
use Tests\TestCase;

/**
 * Feature tests verifying dynamic OnboardingChecklistWidget progress/dismissal, TrialStatusBannerWidget RBAC,
 * and Super Admin /backoffice trial extension action.
 */
class OnboardingChecklistAndBackofficeTrialTest extends TestCase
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
     * Ensure OnboardingChecklistWidget increments dynamically from live tenant records and hides once dismissed by Owner.
     */
    public function test_onboarding_checklist_tracks_live_progress_and_persists_dismissal(): void
    {
        /** Arrange a freshly provisioned company with blank phone/address so initial progress is 0/4. */
        $this->seed(SaasModuleSeeder::class);
        $owner = User::factory()->create();
        $company = app(CompanyProvisioningService::class)->provision($owner, [
            'name' => 'Toko Checklist',
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($company, isQuiet: true);

        $this->assertTrue(OnboardingChecklistWidget::canView());

        Livewire::test(OnboardingChecklistWidget::class)
            ->assertSee('0 dari 4 langkah selesai')
            ->assertSee('Lengkapi Profil Perusahaan')
            ->assertSee('Tambah Produk atau Jasa Pertama');

        /** Act 1: Create first product and first order -> progress automatically rises to 2 dari 4. */
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->firstOrFail();
        $contact = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'code' => 'CUST-CHK-001',
            'name' => 'Pembeli Checklist',
            'is_customer' => true,
        ]);

        Product::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'name' => 'Kopi Robusta',
            'slug' => 'kopi-robusta',
            'type' => ProductType::Goods,
            'track_stock' => true,
        ]);

        Order::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'branch_id' => $branch->getKey(),
            'contact_id' => $contact->getKey(),
            'order_number' => 'INV-CHK-001',
            'channel' => OrderChannel::Invoice,
            'order_status' => OrderStatus::Pending,
            'payment_status' => PaymentStatus::Unpaid,
            'subtotal' => '35000.0000',
            'discount_total' => '0.0000',
            'tax_total' => '0.0000',
            'grand_total' => '35000.0000',
        ]);

        Livewire::test(OnboardingChecklistWidget::class)
            ->assertSee('2 dari 4 langkah selesai');

        /** Act 2: Click "Sembunyikan Panduan" -> persists onboarding_dismissed_at and hides widget. */
        Livewire::test(OnboardingChecklistWidget::class)
            ->call('dismissOnboarding')
            ->assertDontSee('Panduan Memulai Usaha Anda');

        $settings = CompanySetting::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->firstOrFail();
        $this->assertNotNull($settings->onboarding_dismissed_at);
        $this->assertFalse(OnboardingChecklistWidget::canView());
    }

    /**
     * Ensure Cashier and WarehouseStaff never see TrialStatusBannerWidget or OnboardingChecklistWidget,
     * while FinanceAdmin sees informative trial banner without billing CTA.
     */
    public function test_dashboard_trial_and_onboarding_widgets_enforce_staff_rbac(): void
    {
        /** Arrange a trial company with Owner, FinanceAdmin, Cashier, and WarehouseStaff accounts. */
        $this->seed(SaasModuleSeeder::class);
        $owner = User::factory()->create();
        $company = app(CompanyProvisioningService::class)->provision($owner, ['name' => 'Toko RBAC Widget']);

        $financeAdmin = User::factory()->create();
        $cashier = User::factory()->create();
        $warehouseStaff = User::factory()->create();

        $company->users()->attach($financeAdmin->getKey(), ['role' => CompanyRole::FinanceAdmin->value, 'is_owner' => false]);
        $company->users()->attach($cashier->getKey(), ['role' => CompanyRole::Cashier->value, 'is_owner' => false]);
        $company->users()->attach($warehouseStaff->getKey(), ['role' => CompanyRole::WarehouseStaff->value, 'is_owner' => false]);

        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($company, isQuiet: true);

        /** Owner sees both widgets including the billing upgrade CTA. */
        $this->actingAs($owner);
        $this->assertTrue(TrialStatusBannerWidget::canView());
        $this->assertTrue(OnboardingChecklistWidget::canView());
        Livewire::test(TrialStatusBannerWidget::class)
            ->assertSee('Masa Free Trial Aktif')
            ->assertSee('Lihat Paket & Upgrade');

        /** FinanceAdmin sees informational trial banner without upgrade CTA and does not see Owner onboarding checklist. */
        $this->actingAs($financeAdmin);
        $this->assertTrue(TrialStatusBannerWidget::canView());
        $this->assertFalse(OnboardingChecklistWidget::canView());
        Livewire::test(TrialStatusBannerWidget::class)
            ->assertSee('Masa Free Trial Aktif')
            ->assertDontSee('Lihat Paket & Upgrade');

        /** Cashier and WarehouseStaff cannot view either widget. */
        foreach ([$cashier, $warehouseStaff] as $staff) {
            $this->actingAs($staff);
            $this->assertFalse(TrialStatusBannerWidget::canView());
            $this->assertFalse(OnboardingChecklistWidget::canView());
        }
    }

    /**
     * Ensure Super Admin in /backoffice can run the "Perpanjang Trial" action (+14 Hari) to reactivate an expired company.
     */
    public function test_backoffice_super_admin_can_extend_expired_company_trial(): void
    {
        /** Arrange a trial company whose 14-day trial has already expired. */
        Carbon::setTestNow(Carbon::parse('2026-12-01 09:00:00'));
        $this->seed(SaasModuleSeeder::class);

        $owner = User::factory()->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $company = app(CompanyProvisioningService::class)->provision($owner, ['name' => 'CV Perpanjang Trial']);

        Carbon::setTestNow(Carbon::parse('2026-12-20 09:00:00'));
        $this->assertFalse($company->hasActiveModule('accounting'));
        $this->assertTrue($company->hasExpiredTrial());

        /** Act by executing the /backoffice "Perpanjang Trial" row action (+14 days) as Super Admin. */
        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListCompanies::class)
            ->assertCanSeeTableRecords([$company])
            ->assertSee('Trial Habis (Starter)')
            ->callTableAction('extendTrial', $company, [
                'extra_days' => 14,
            ])
            ->assertHasNoTableActionErrors();

        /** Assert company trial is extended by +14 days from now() and CashBankPage immediately returns 200 OK. */
        $company->refresh();
        $this->assertSame('2027-01-03 09:00:00', $company->trial_ends_at?->format('Y-m-d H:i:s'));
        $this->assertTrue($company->isOnActiveTrial());
        $this->assertTrue($company->hasActiveModule('accounting'));
        $this->assertSame('Trial (Sisa 14 Hari)', $company->subscriptionStatusLabel());

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($company, isQuiet: true);

        $this->get(CashBankPage::getUrl(['tenant' => $company]))->assertOk();
    }
}

