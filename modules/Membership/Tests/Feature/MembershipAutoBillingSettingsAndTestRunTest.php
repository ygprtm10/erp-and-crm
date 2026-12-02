<?php

declare(strict_types=1);

namespace Modules\Membership\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Membership\Models\MemberSubscription;
use Modules\Platform\Filament\Tenant\Pages\CompanySettingsPage;
use Modules\Platform\Models\CompanySetting;
use Modules\Transaction\Models\Order;
use Tests\TestCase;

/**
 * Feature tests verifying CompanySettingsPage auto-billing schedule UI, dry-run simulation, test execution, Artisan options, and module isolation.
 */
class MembershipAutoBillingSettingsAndTestRunTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reset Filament tenant context and Carbon test clock after each test case.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null, isQuiet: true);
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    /**
     * Verify Kost Harmoni can view, update, and validate auto-billing schedule settings on CompanySettingsPage.
     */
    public function test_kost_harmoni_can_configure_auto_billing_schedule_settings_on_company_settings_page(): void
    {
        $this->seed(DatabaseSeeder::class);

        $kostOwner = User::query()->where('email', 'kost@test.com')->firstOrFail();
        $kostHarmoni = Company::query()->where('slug', 'kost-harmoni')->firstOrFail();

        $this->actingAs($kostOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($kostHarmoni, isQuiet: true);

        $this->get(CompanySettingsPage::getUrl(['tenant' => $kostHarmoni]))->assertOk();

        Livewire::test(CompanySettingsPage::class)
            ->assertSee('Tagihan Perpanjangan Otomatis (Membership)')
            ->assertSee('Simulasi Tagihan (Dry Run)')
            ->assertSee('Jalankan Uji Auto-Billing Sekarang')
            ->fillForm([
                'membership_auto_billing_enabled' => true,
                'membership_renewal_days_before' => 10,
                'membership_auto_billing_time' => '09:15',
                'membership_auto_billing_send_whatsapp' => false,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->firstOrFail();

        $this->assertTrue($settings->membership_auto_billing_enabled);
        $this->assertSame(10, $settings->membership_renewal_days_before);
        $this->assertSame('09:15', $settings->membership_auto_billing_time);
        $this->assertFalse($settings->membership_auto_billing_send_whatsapp);
    }

    /**
     * Verify Kost Harmoni can run dry-run simulation and manual test-run actions safely from CompanySettingsPage.
     */
    public function test_kost_harmoni_dry_run_simulation_and_test_run_actions_on_company_settings_page(): void
    {
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true], 200),
        ]);

        $kostOwner = User::query()->where('email', 'kost@test.com')->firstOrFail();
        $kostHarmoni = Company::query()->where('slug', 'kost-harmoni')->firstOrFail();

        CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->firstOrFail()
            ->update([
                'fonnte_token' => 'kost-test-token',
                'membership_auto_billing_enabled' => true,
                'membership_renewal_days_before' => 7,
            ]);

        /** Set resident KST-MBR-001 to expire on 2026-12-25 and KST-MBR-002 far in the future. */
        $targetExpiry = CarbonImmutable::parse('2026-12-25 12:00:00', 'Asia/Jakarta')->setTimezone('UTC');
        $farExpiry = CarbonImmutable::parse('2027-02-15 12:00:00', 'Asia/Jakarta')->setTimezone('UTC');

        $residentOne = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->where('member_code', 'KST-MBR-001')
            ->with('contact')
            ->firstOrFail();
        $residentOne->update(['expires_at' => $targetExpiry]);

        $residentTwo = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->where('member_code', 'KST-MBR-002')
            ->firstOrFail();
        $residentTwo->update(['expires_at' => $farExpiry]);

        $this->actingAs($kostOwner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($kostHarmoni, isQuiet: true);

        $ordersBefore = Order::query()->withoutGlobalScope('company')->count();

        /** Step 1: Run Dry Run simulation with reference_date 2026-12-20 -> KST-MBR-001 eligible, zero DB writes. */
        $component = Livewire::test(CompanySettingsPage::class)
            ->callAction(
                TestAction::make('simulateAutoBilling')->schemaComponent('membership_auto_billing_section', 'form'),
                data: ['reference_date' => '2026-12-20'],
            )
            ->assertHasNoActionErrors()
            ->assertSee('Hasil Simulasi Auto-Billing (Dry Run)')
            ->assertSee($residentOne->contact->name);

        $this->assertSame($ordersBefore, Order::query()->withoutGlobalScope('company')->count());
        Http::assertNothingSent();

        /** Step 2: Run Uji Auto-Billing Sekarang with send_whatsapp = false -> creates 1 order, no Fonnte call, no last_run_at lock. */
        $component->callAction(
            TestAction::make('runAutoBillingNow')->schemaComponent('membership_auto_billing_section', 'form'),
            data: [
                'reference_date' => '2026-12-20',
                'send_whatsapp' => false,
            ],
        )->assertHasNoActionErrors();

        $this->assertSame(
            1,
            Order::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $kostHarmoni->getKey())
                ->where('renewal_for_membership_id', $residentOne->getKey())
                ->count(),
        );
        Http::assertNothingSent();

        $settings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->firstOrFail();
        $this->assertNull($settings->membership_auto_billing_last_run_at);

        /** Step 3: Re-running Uji Auto-Billing Sekarang must remain idempotent (still 1 order). */
        $component->callAction(
            TestAction::make('runAutoBillingNow')->schemaComponent('membership_auto_billing_section', 'form'),
            data: [
                'reference_date' => '2026-12-20',
                'send_whatsapp' => false,
            ],
        )->assertHasNoActionErrors();

        $this->assertSame(
            1,
            Order::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $kostHarmoni->getKey())
                ->where('renewal_for_membership_id', $residentOne->getKey())
                ->count(),
        );

        /** Step 4: Dismiss simulation panel cleanly. */
        $component->call('clearSimulationResult')
            ->assertDontSee('Hasil Simulasi Auto-Billing (Dry Run)');
    }

    /**
     * Verify Artisan command supports --company, --date, --dry-run, --force, --no-whatsapp, and respects schedule lock without --force.
     */
    public function test_artisan_command_supports_simulation_force_no_whatsapp_and_schedule_gating(): void
    {
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response(['status' => true], 200),
        ]);

        $kostHarmoni = Company::query()->where('slug', 'kost-harmoni')->firstOrFail();
        $bimbelCerdas = Company::query()->where('slug', 'bimbel-cerdas')->firstOrFail();

        CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->firstOrFail()
            ->update([
                'timezone' => 'Asia/Jakarta',
                'fonnte_token' => 'kost-cli-token',
                'membership_auto_billing_enabled' => true,
                'membership_renewal_days_before' => 7,
                'membership_auto_billing_time' => '09:00',
                'membership_auto_billing_send_whatsapp' => true,
                'membership_auto_billing_last_run_at' => null,
            ]);

        CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $bimbelCerdas->getKey())
            ->update(['membership_auto_billing_enabled' => false]);

        $resident = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->where('member_code', 'KST-MBR-001')
            ->firstOrFail();

        $resident->update([
            'expires_at' => CarbonImmutable::parse('2026-12-25 12:00:00', 'Asia/Jakarta')->setTimezone('UTC'),
        ]);

        /** Case 1: --dry-run --force --date=2026-12-20 previews AKAN DITAGIH without touching DB or Fonnte. */
        $this->artisan('membership:generate-renewal-invoices', [
            '--company' => 'kost-harmoni',
            '--date' => '2026-12-20',
            '--dry-run' => true,
            '--force' => true,
        ])
            ->expectsOutputToContain('AKAN DITAGIH')
            ->assertExitCode(0);

        $this->assertSame(0, Order::query()->withoutGlobalScope('company')->whereNotNull('renewal_for_membership_id')->count());
        Http::assertNothingSent();

        /** Case 2: Normal scheduler run BEFORE 09:00 WIB (at 08:59 WIB) must NOT execute. */
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-20 08:59:00', 'Asia/Jakarta')->setTimezone('UTC'));
        $this->artisan('membership:generate-renewal-invoices')->assertExitCode(0);
        $this->assertSame(0, Order::query()->withoutGlobalScope('company')->whereNotNull('renewal_for_membership_id')->count());

        /** Case 3: Normal scheduler run AT 09:00 WIB executes once, sets last_run_at, and ignores subsequent run same day. */
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-20 09:00:00', 'Asia/Jakarta')->setTimezone('UTC'));
        $this->artisan('membership:generate-renewal-invoices')->assertExitCode(0);

        $this->assertSame(
            1,
            Order::query()->withoutGlobalScope('company')->where('renewal_for_membership_id', $resident->getKey())->count(),
        );

        $kostSettings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->firstOrFail();
        $this->assertNotNull($kostSettings->membership_auto_billing_last_run_at);

        /** Second resident becomes due later the same day -> scheduler without --force skips because already ran today. */
        $residentTwo = MemberSubscription::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $kostHarmoni->getKey())
            ->where('member_code', 'KST-MBR-002')
            ->firstOrFail();
        $residentTwo->update([
            'expires_at' => CarbonImmutable::parse('2026-12-25 12:00:00', 'Asia/Jakarta')->setTimezone('UTC'),
        ]);

        Carbon::setTestNow(CarbonImmutable::parse('2026-12-20 09:05:00', 'Asia/Jakarta')->setTimezone('UTC'));
        $this->artisan('membership:generate-renewal-invoices')->assertExitCode(0);
        $this->assertSame(
            0,
            Order::query()->withoutGlobalScope('company')->where('renewal_for_membership_id', $residentTwo->getKey())->count(),
        );

        /** Case 4: --force --no-whatsapp bypasses daily lock and creates invoice for residentTwo without calling Fonnte. */
        Http::fake();
        $this->artisan('membership:generate-renewal-invoices', [
            '--company' => 'kost-harmoni',
            '--force' => true,
            '--no-whatsapp' => true,
        ])->assertExitCode(0);

        $this->assertSame(
            1,
            Order::query()->withoutGlobalScope('company')->where('renewal_for_membership_id', $residentTwo->getKey())->count(),
        );
        Http::assertNothingSent();
    }

    /**
     * Verify non-membership tenant Toko Maju cannot see auto-billing settings or simulation buttons on CompanySettingsPage.
     */
    public function test_toko_maju_without_membership_module_does_not_see_auto_billing_controls(): void
    {
        $this->seed(DatabaseSeeder::class);

        $ownerToko = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $this->actingAs($ownerToko);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        Livewire::test(CompanySettingsPage::class)
            ->assertDontSee('Tagihan Perpanjangan Otomatis (Membership)')
            ->assertDontSee('Simulasi Tagihan (Dry Run)')
            ->assertDontSee('Jalankan Uji Auto-Billing Sekarang');
    }
}
