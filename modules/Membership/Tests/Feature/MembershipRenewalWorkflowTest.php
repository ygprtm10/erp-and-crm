<?php

declare(strict_types=1);

namespace Modules\Membership\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Membership\Enums\MembershipStatus;
use Modules\Membership\Filament\Resources\MemberSubscriptionResource;
use Modules\Membership\Filament\Resources\MemberSubscriptionResource\Pages\ListMemberSubscriptions;
use Modules\Membership\Models\MembershipPlan;
use Modules\Membership\Models\MemberSubscription;
use Modules\Platform\Filament\Tenant\Pages\CompanySettingsPage;
use Modules\Platform\Models\CompanySetting;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Models\Order;
use Tests\TestCase;

/**
 * Feature tests covering walk-in registration, inline contact creation, /pay access, renewal actions, scheduler command, and non-membership isolation.
 */
class MembershipRenewalWorkflowTest extends TestCase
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
     * Ensure Kost Harmoni walk-in registration with inline contact creation produces an accessible /pay invoice and idempotent renewals.
     */
    public function test_kost_harmoni_registers_member_with_inline_contact_and_issues_idempotent_renewals(): void
    {
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true, 'detail' => 'ok'], 200),
        ]);

        $kostOwner = User::query()->where('email', 'kost@test.com')->firstOrFail();
        $kostHarmoni = Company::query()->where('slug', 'kost-harmoni')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $kostHarmoni->getKey())->firstOrFail();
        $plan = MembershipPlan::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->where('code', 'KOST-MONTHLY-30')
            ->firstOrFail();

        CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->update(['fonnte_token' => 'kost-fonnte-token']);

        $this->actingAs($kostOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($kostHarmoni, isQuiet: true);

        /** Act 1: Open Daftar Member Baru modal, add inline contact, and submit send_invoice. */
        Livewire::test(ListMemberSubscriptions::class)
            ->mountAction('registerNewMember')
            ->callAction(TestAction::make('createOption')->schemaComponent('contact_id'), data: [
                'name' => 'Rizky Penghuni Baru',
                'phone' => '081299991234',
                'email' => 'rizky.kost@example.com',
                'notes' => 'Lantai 2',
            ])
            ->setActionData([
                'branch_id' => $branch->getKey(),
                'membership_plan_id' => $plan->getKey(),
                'unit_label' => 'Kamar B-201',
                'start_date' => now()->toDateString(),
                'due_date' => now()->addDays(5)->toDateString(),
                'payment_action' => 'send_invoice',
                'send_whatsapp' => true,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $newContact = Contact::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->where('name', 'Rizky Penghuni Baru')
            ->firstOrFail();

        $newSubscription = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->where('contact_id', $newContact->getKey())
            ->firstOrFail();

        $initialOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->findOrFail($newSubscription->pending_renewal_order_id);

        $this->assertSame(MembershipStatus::Pending, $newSubscription->status);
        $this->assertSame(PaymentStatus::Unpaid, $initialOrder->payment_status);
        $this->assertSame('Kamar B-201', $newSubscription->unit_label);

        /** Guest public /pay/{slug}/{orderNumber} page must return HTTP 200 with order details. */
        auth()->logout();
        $this->get('/pay/'.$kostHarmoni->slug.'/'.$initialOrder->order_number)
            ->assertOk()
            ->assertSee($initialOrder->order_number);

        /** Act 2: Re-authenticate as Kost Harmoni and test batch + row renewal actions idempotently. */
        $this->actingAs($kostOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($kostHarmoni, isQuiet: true);

        $dueResident = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->where('member_code', 'KST-MBR-001')
            ->firstOrFail();

        $dueResident->update(['expires_at' => now()->addDays(3)]);

        /** First click on Header Action "Terbitkan Tagihan Jatuh Tempo" creates 1 renewal order. */
        Livewire::test(ListMemberSubscriptions::class)
            ->callAction('generateDueRenewals', data: ['send_whatsapp' => true])
            ->assertHasNoActionErrors();

        $this->assertSame(
            1,
            Order::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $kostHarmoni->getKey())
                ->where('renewal_for_membership_id', $dueResident->getKey())
                ->count(),
        );

        /** Second click on Header Action must NOT create a duplicate invoice. */
        Livewire::test(ListMemberSubscriptions::class)
            ->callAction('generateDueRenewals', data: ['send_whatsapp' => true])
            ->assertHasNoActionErrors();

        $this->assertSame(
            1,
            Order::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $kostHarmoni->getKey())
                ->where('renewal_for_membership_id', $dueResident->getKey())
                ->count(),
        );

        /** Verify row action for another active resident (KST-MBR-002) creates 1 renewal order and hides afterwards. */
        $secondResident = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->where('member_code', 'KST-MBR-002')
            ->firstOrFail();

        Livewire::test(ListMemberSubscriptions::class)
            ->callAction(TestAction::make('generateRenewalInvoice')->table($secondResident), data: [
                'send_whatsapp' => false,
            ])
            ->assertHasNoActionErrors()
            ->assertTableActionHidden('generateRenewalInvoice', $secondResident->fresh())
            ->assertTableActionVisible('openPaymentLink', $secondResident->fresh())
            ->assertTableActionVisible('resendRenewalWhatsApp', $secondResident->fresh())
            ->callAction(TestAction::make('resendRenewalWhatsApp')->table($secondResident->fresh()))
            ->assertHasNoActionErrors();

        /** Verify bulk renewal action creates invoices only for eligible unselected cycles and skips already billed ones. */
        $bulkContact = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $kostHarmoni->getKey(),
            'code' => 'KST-BULK-01',
            'name' => 'Bulk Penghuni',
            'phone' => '081366669999',
            'is_customer' => true,
            'is_member' => true,
        ]);

        $bulkResident = MemberSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $kostHarmoni->getKey(),
            'contact_id' => $bulkContact->getKey(),
            'membership_plan_id' => $plan->getKey(),
            'branch_id' => $branch->getKey(),
            'member_code' => 'KST-MBR-BULK',
            'qr_token' => 'kost_bulk_qr_001',
            'status' => MembershipStatus::Active,
            'starts_at' => now()->subDays(25),
            'expires_at' => now()->addDays(5),
        ]);

        Livewire::test(ListMemberSubscriptions::class)
            ->selectTableRecords([$dueResident->getKey(), $bulkResident->getKey()])
            ->callAction(TestAction::make('bulkGenerateRenewalInvoices')->table()->bulk(), data: ['send_whatsapp' => false])
            ->assertHasNoActionErrors();

        $this->assertSame(
            1,
            Order::query()->withoutGlobalScope('company')->where('renewal_for_membership_id', $dueResident->getKey())->count(),
        );
        $this->assertSame(
            1,
            Order::query()->withoutGlobalScope('company')->where('renewal_for_membership_id', $bulkResident->getKey())->count(),
        );
    }

    /**
     * Ensure Bimbel Cerdas supports session-quota renewal invoicing and manual settlement via /pay or direct payment.
     */
    public function test_bimbel_cerdas_registers_and_renews_session_quota_student_subscriptions(): void
    {
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true, 'detail' => 'ok'], 200),
        ]);

        $bimbelOwner = User::query()->where('email', 'bimbel@test.com')->firstOrFail();
        $bimbelCerdas = Company::query()->where('slug', 'bimbel-cerdas')->firstOrFail();
        $branch = Branch::query()->withoutGlobalScope('company')->where('company_id', $bimbelCerdas->getKey())->firstOrFail();
        $privatePlan = MembershipPlan::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $bimbelCerdas->getKey())
            ->where('code', 'BMB-PRIVAT-12')
            ->firstOrFail();

        $studentContact = Contact::query()->withoutGlobalScope('company')->create([
            'company_id' => $bimbelCerdas->getKey(),
            'code' => 'SIS-NEW-01',
            'name' => 'Naufal Siswa Baru',
            'phone' => '081377779999',
            'is_customer' => true,
        ]);

        $this->actingAs($bimbelOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($bimbelCerdas, isQuiet: true);

        /** Register new student in paid_now_manual mode -> immediately active with 12 sessions. */
        Livewire::test(ListMemberSubscriptions::class)
            ->callAction('registerNewMember', data: [
                'branch_id' => $branch->getKey(),
                'contact_id' => $studentContact->getKey(),
                'membership_plan_id' => $privatePlan->getKey(),
                'unit_label' => 'Kelas Privat Fisika',
                'start_date' => now()->toDateString(),
                'due_date' => now()->addDays(7)->toDateString(),
                'payment_action' => 'paid_now_manual',
                'payment_method' => 'cash',
            ])
            ->assertHasNoActionErrors();

        $studentSub = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $bimbelCerdas->getKey())
            ->where('contact_id', $studentContact->getKey())
            ->firstOrFail();

        $this->assertSame(MembershipStatus::Active, $studentSub->status);
        $this->assertSame(12, $studentSub->remaining_visits);
        $this->assertSame('Kelas Privat Fisika', $studentSub->unit_label);

        /** Simulate 11 sessions consumed (remaining_visits = 1) -> batch generator issues 1 renewal invoice. */
        $studentSub->update(['remaining_visits' => 1, 'total_visits_used' => 11]);

        Livewire::test(ListMemberSubscriptions::class)
            ->callAction('generateDueRenewals', data: ['send_whatsapp' => false])
            ->assertHasNoActionErrors();

        $this->assertSame(
            1,
            Order::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $bimbelCerdas->getKey())
                ->where('renewal_for_membership_id', $studentSub->getKey())
                ->count(),
        );
    }

    /**
     * Ensure Artisan command processes only active membership tenants with auto-billing enabled and stays idempotent across runs.
     */
    public function test_artisan_command_processes_enabled_membership_tenants_idempotently_and_ignores_others(): void
    {
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true, 'detail' => 'ok'], 200),
        ]);

        $kostHarmoni = Company::query()->where('slug', 'kost-harmoni')->firstOrFail();
        $bimbelCerdas = Company::query()->where('slug', 'bimbel-cerdas')->firstOrFail();
        $gymSehat = Company::query()->where('slug', 'gym-sehat')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        /** Disable auto-billing on Gym Sehat to verify the toggle is respected. */
        CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $gymSehat->getKey())
            ->update(['membership_auto_billing_enabled' => false]);

        /** Set 1 Kost Harmoni resident and 1 Bimbel Cerdas student due within 7 days, and 1 Gym Sehat member due within 7 days. */
        $kostSub = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->where('member_code', 'KST-MBR-001')
            ->firstOrFail();
        $kostSub->update(['expires_at' => now()->addDays(2)]);

        $bimbelSub = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $bimbelCerdas->getKey())
            ->where('member_code', 'BMB-MBR-002')
            ->firstOrFail();
        $bimbelSub->update(['remaining_visits' => 1]);

        $gymSub = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $gymSehat->getKey())
            ->where('member_code', 'MBR-00001')
            ->firstOrFail();
        $gymSub->update(['expires_at' => now()->addDays(2)]);

        /** Dry-run must not persist any renewal orders. */
        $this->artisan('membership:generate-renewal-invoices', ['--dry-run' => true])
            ->assertExitCode(0);

        $this->assertSame(0, Order::query()->withoutGlobalScope('company')->whereNotNull('renewal_for_membership_id')->count());

        /** Run command twice consecutively -> 1 invoice each for Kost Harmoni & Bimbel Cerdas, 0 for Gym Sehat & Toko Maju. */
        $this->artisan('membership:generate-renewal-invoices')->assertExitCode(0);
        $this->artisan('membership:generate-renewal-invoices')->assertExitCode(0);

        $this->assertSame(
            1,
            Order::query()->withoutGlobalScope('company')->where('company_id', $kostHarmoni->getKey())->whereNotNull('renewal_for_membership_id')->count(),
        );
        $this->assertSame(
            1,
            Order::query()->withoutGlobalScope('company')->where('company_id', $bimbelCerdas->getKey())->whereNotNull('renewal_for_membership_id')->count(),
        );
        $this->assertSame(
            0,
            Order::query()->withoutGlobalScope('company')->where('company_id', $gymSehat->getKey())->whereNotNull('renewal_for_membership_id')->count(),
        );
        $this->assertSame(
            0,
            Order::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->whereNotNull('renewal_for_membership_id')->count(),
        );
    }

    /**
     * Ensure non-membership tenants (Toko Maju & Kilat Laundry) cannot see membership settings or access membership pages.
     */
    public function test_non_membership_tenants_hide_auto_billing_settings_and_receive_403_on_membership_pages(): void
    {
        $this->seed(DatabaseSeeder::class);

        $ownerToko = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $ownerLaundry = User::query()->where('email', 'laundry@test.com')->firstOrFail();
        $kilatLaundry = Company::query()->where('slug', 'kilat-laundry')->firstOrFail();

        $kostOwner = User::query()->where('email', 'kost@test.com')->firstOrFail();
        $kostHarmoni = Company::query()->where('slug', 'kost-harmoni')->firstOrFail();

        /** Toko Maju cannot see membership auto-billing section and gets 403 on Membership resource. */
        $this->actingAs($ownerToko);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        Livewire::test(CompanySettingsPage::class)
            ->assertDontSee('Tagihan Perpanjangan Otomatis (Membership)');

        $this->get(MemberSubscriptionResource::getUrl('index', ['tenant' => $tokoMaju]))
            ->assertForbidden();

        $this->flushSession();

        /** Kilat Laundry cannot see membership auto-billing section and gets 403 on Membership resource. */
        $this->actingAs($ownerLaundry);
        Filament::setTenant($kilatLaundry, isQuiet: true);

        Livewire::test(CompanySettingsPage::class)
            ->assertDontSee('Tagihan Perpanjangan Otomatis (Membership)');

        $this->get(MemberSubscriptionResource::getUrl('index', ['tenant' => $kilatLaundry]))
            ->assertForbidden();

        $this->flushSession();

        /** Kost Harmoni (membership active) CAN see and update the auto-billing settings section. */
        $this->actingAs($kostOwner);
        Filament::setTenant($kostHarmoni, isQuiet: true);

        Livewire::test(CompanySettingsPage::class)
            ->assertSee('Tagihan Perpanjangan Otomatis (Membership)')
            ->fillForm([
                'membership_auto_billing_enabled' => false,
                'membership_renewal_days_before' => 14,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $kostSettings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->firstOrFail();

        $this->assertFalse($kostSettings->membership_auto_billing_enabled);
        $this->assertSame(14, $kostSettings->membership_renewal_days_before);

        /** Verify 1..30 validation on membership_renewal_days_before. */
        Livewire::test(CompanySettingsPage::class)
            ->fillForm([
                'membership_auto_billing_enabled' => true,
                'membership_renewal_days_before' => 0,
            ])
            ->call('save')
            ->assertHasFormErrors(['membership_renewal_days_before']);

        Livewire::test(CompanySettingsPage::class)
            ->fillForm([
                'membership_auto_billing_enabled' => true,
                'membership_renewal_days_before' => 31,
            ])
            ->call('save')
            ->assertHasFormErrors(['membership_renewal_days_before']);
    }
}
