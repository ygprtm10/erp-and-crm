<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransDisplayMode;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\PaymentGatewayMode;
use Modules\Platform\Filament\Tenant\Pages\ActiveModulesPage;
use Modules\Platform\Filament\Tenant\Pages\CompanySettingsPage;
use Modules\Platform\Filament\Tenant\Resources\TenantBankAccountResource;
use Modules\Platform\Filament\Tenant\Resources\TenantBankAccountResource\Pages\CreateTenantBankAccount;
use Modules\Platform\Filament\Tenant\Resources\TenantBankAccountResource\Pages\ListTenantBankAccounts;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Platform\Models\CompanySetting;
use Tests\TestCase;

/**
 * Feature tests verifying tenant-scoped Platform UI pages, BYOG settings, and manual payment method isolation.
 */
class TenantPlatformPagesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure seeded tenant owners can render permitted Platform pages and are blocked across tenants.
     */
    public function test_tenant_pages_and_bank_account_resource_enforce_cross_tenant_isolation(): void
    {
        /** Arrange seeded demo tenants (Toko Maju = own_midtrans, CV Mandiri Jasa = manual_only). */
        $this->seed(DatabaseSeeder::class);

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $jasaOwner = User::query()->where('email', 'jasa@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $cvMandiri = Company::query()->where('slug', 'cv-mandiri-jasa')->firstOrFail();

        $jasaBankAccount = CompanyBankAccount::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $cvMandiri->getKey())
            ->firstOrFail();

        /** Act and assert owner1 accesses Toko Maju pages cleanly and cannot access CV Mandiri Jasa URLs. */
        $this->actingAs($owner1);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        $this->get(CompanySettingsPage::getUrl(['tenant' => $tokoMaju]))->assertOk();
        $this->get(ActiveModulesPage::getUrl(['tenant' => $tokoMaju]))
            ->assertOk()
            ->assertSee('Kasir POS')
            ->assertSee('Akuntansi & Laporan Keuangan');
        $this->get(TenantBankAccountResource::getUrl('index', ['tenant' => $tokoMaju]))->assertOk();
        $this->get(TenantBankAccountResource::getUrl('create', ['tenant' => $tokoMaju]))->assertOk();

        /** Assert owner1 is blocked from accessing CV Mandiri Jasa routes or editing CV Mandiri Jasa's manual payment method. */
        $this->get('/app/'.$cvMandiri->slug.'/company-settings-page')->assertNotFound();
        $this->get('/app/'.$tokoMaju->slug.'/tenant-bank-accounts/'.$jasaBankAccount->getKey().'/edit')->assertNotFound();

        $this->flushSession();

        /** Assert jasaOwner accesses CV Mandiri Jasa settings/modules/manual payment methods cleanly. */
        $this->actingAs($jasaOwner);
        Filament::setTenant($cvMandiri, isQuiet: true);

        $this->get(CompanySettingsPage::getUrl(['tenant' => $cvMandiri]))->assertOk();
        $this->get(ActiveModulesPage::getUrl(['tenant' => $cvMandiri]))
            ->assertOk()
            ->assertSee('Inventori & Stok Gudang');
        $this->get(TenantBankAccountResource::getUrl('index', ['tenant' => $cvMandiri]))->assertOk();
    }

    /**
     * Ensure CompanySettingsPage saves BYOG settings strictly for the active tenant without affecting other tenants.
     */
    public function test_company_settings_page_saves_only_active_tenant_settings(): void
    {
        /** Arrange seeded demo tenants. */
        $this->seed(DatabaseSeeder::class);

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();

        $this->actingAs($owner1);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        /** Act by updating Toko Maju settings via Livewire page submission. */
        Livewire::test(CompanySettingsPage::class)
            ->assertDontSee('BYOG Display Mode')
            ->assertDontSee('BYOG Default Mode')
            ->fillForm([
                'currency' => 'SGD',
                'tax_rate' => '9.00',
                'timezone' => 'Asia/Makassar',
                'invoice_prefix' => 'MAJU-',
                'fonnte_token' => 'toko-maju-fonnte',
                'payment_gateway_mode' => PaymentGatewayMode::OwnMidtrans->value,
                'midtrans_is_production' => true,
                'midtrans_merchant_id' => 'MAJU-M01',
                'midtrans_server_key' => 'Mid-server-toko-maju',
                'midtrans_client_key' => 'Mid-client-toko-maju',
                'midtrans_enabled_core_channels' => [MidtransCoreChannel::Qris->value, MidtransCoreChannel::MandiriVa->value],
            ])
            ->assertSee('Metode Pembayaran Midtrans Aktif')
            ->call('save')
            ->assertHasNoFormErrors();

        $tokoSettings = CompanySetting::query()->withoutGlobalScope('company')->where('company_id', $tokoMaju->getKey())->firstOrFail();
        $rusunSettings = CompanySetting::query()->withoutGlobalScope('company')->where('company_id', $rusunawa->getKey())->firstOrFail();

        /** Assert Toko Maju updated while Rusunawa Sejahtera remained completely isolated. */
        $this->assertSame('SGD', $tokoSettings->currency);
        $this->assertSame('MAJU-', $tokoSettings->invoice_prefix);
        $this->assertSame(PaymentGatewayMode::OwnMidtrans, $tokoSettings->payment_gateway_mode);
        $this->assertSame(['qris', 'mandiri_va'], $tokoSettings->midtrans_enabled_core_channels);
        $this->assertSame('Mid-server-toko-maju', $tokoSettings->midtrans_server_key);

        $this->assertSame('IDR', $rusunSettings->currency);
        $this->assertSame('DEMO-RUSUN-M01', $rusunSettings->midtrans_merchant_id);
    }

    /**
     * Ensure TenantBankAccountResource listing shows only manual payment methods owned by the active tenant.
     */
    public function test_bank_account_resource_table_displays_only_active_tenant_records(): void
    {
        /** Arrange manual payment methods for both Toko Maju and Rusunawa Sejahtera. */
        $this->seed(DatabaseSeeder::class);

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $rusunawa = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();

        $tokoAccount = CompanyBankAccount::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'type' => ManualPaymentMethodType::BankTransfer,
            'label' => 'Mandiri Cadangan',
            'bank_name' => 'Mandiri',
            'account_number' => '111000222',
            'account_holder' => 'Toko Maju Owner',
        ]);

        $rusunAccount = CompanyBankAccount::query()->withoutGlobalScope('company')->create([
            'company_id' => $rusunawa->getKey(),
            'type' => ManualPaymentMethodType::BankTransfer,
            'label' => 'BNI Rusunawa',
            'bank_name' => 'BNI',
            'account_number' => '888000999',
            'account_holder' => 'Rusunawa Sejahtera Owner',
        ]);

        $this->actingAs($owner1);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        /** Assert Livewire table lists only Toko Maju's manual payment method. */
        Livewire::test(ListTenantBankAccounts::class)
            ->assertCanSeeTableRecords([$tokoAccount])
            ->assertCanNotSeeTableRecords([$rusunAccount]);
    }

    /**
     * Ensure tenants can create both bank transfer and static QRIS methods with image uploads, and see BYOG webhook URL.
     */
    public function test_bank_account_resource_creates_bank_and_static_qris_with_image_and_settings_shows_webhook_url(): void
    {
        /** Arrange seeded Toko Maju and fake public storage disk. */
        $this->seed(DatabaseSeeder::class);
        Storage::fake('public');

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $this->actingAs($owner1);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        /** Act 1: Create a bank transfer method via CreateTenantBankAccount Livewire form. */
        Livewire::test(CreateTenantBankAccount::class)
            ->fillForm([
                'type' => ManualPaymentMethodType::BankTransfer->value,
                'label' => 'Mandiri Operasional UI',
                'bank_name' => 'Bank Mandiri',
                'account_number' => '144000999888',
                'account_holder' => 'PT Toko Maju',
                'is_active' => true,
                'is_primary' => false,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        /** Act 2: Create a static QRIS method with an uploaded PNG image. */
        $fakeQris = UploadedFile::fake()->image('qris-toko-maju.png', 400, 400);

        Livewire::test(CreateTenantBankAccount::class)
            ->fillForm([
                'type' => ManualPaymentMethodType::QrisStatic->value,
                'label' => 'QRIS Kasir UI',
                'account_holder' => 'Toko Maju Merchant',
                'qris_nmid' => 'ID102026000012345',
                'qris_image_path' => $fakeQris,
                'instructions' => 'Scan QRIS dan unggah bukti transaksi.',
                'is_active' => true,
                'is_primary' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $qrisRecord = CompanyBankAccount::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('label', 'QRIS Kasir UI')
            ->firstOrFail();

        $this->assertSame(ManualPaymentMethodType::QrisStatic, $qrisRecord->type);
        $this->assertNotNull($qrisRecord->qris_image_path);
        Storage::disk('public')->assertExists((string) $qrisRecord->qris_image_path);

        /** Act 3: Verify CompanySettingsPage renders the tenant BYOG webhook URL when own_midtrans is selected. */
        Livewire::test(CompanySettingsPage::class)
            ->set('data.payment_gateway_mode', PaymentGatewayMode::OwnMidtrans->value)
            ->assertSee('/api/webhooks/midtrans/tenant/toko-maju');
    }

    /**
     * Ensure CompanySettingsPage validates (5..1440) and persists midtrans_expiry_minutes into CompanySetting & resolver.
     */
    public function test_company_settings_persists_and_validates_midtrans_expiry_minutes(): void
    {
        $this->seed(DatabaseSeeder::class);

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $this->actingAs($owner1);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        Livewire::test(CompanySettingsPage::class)
            ->fillForm([
                'payment_gateway_mode' => PaymentGatewayMode::OwnMidtrans->value,
                'midtrans_is_production' => false,
                'midtrans_merchant_id' => 'G123456789',
                'midtrans_server_key' => 'SB-Mid-server-valid-key',
                'midtrans_client_key' => 'SB-Mid-client-valid-key',
                'midtrans_expiry_minutes' => 45,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->firstOrFail();

        $this->assertSame(45, $settings->midtrans_expiry_minutes);
        $this->assertSame(45, app(\Modules\Platform\Services\PaymentGatewayResolver::class)->resolveTenantByogConfig($tokoMaju)['expiry_minutes']);

        Livewire::test(CompanySettingsPage::class)
            ->fillForm([
                'payment_gateway_mode' => PaymentGatewayMode::OwnMidtrans->value,
                'midtrans_server_key' => 'SB-Mid-server-valid-key',
                'midtrans_client_key' => 'SB-Mid-client-valid-key',
                'midtrans_expiry_minutes' => 4,
            ])
            ->call('save')
            ->assertHasFormErrors(['midtrans_expiry_minutes']);

        Livewire::test(CompanySettingsPage::class)
            ->fillForm([
                'payment_gateway_mode' => PaymentGatewayMode::OwnMidtrans->value,
                'midtrans_server_key' => 'SB-Mid-server-valid-key',
                'midtrans_client_key' => 'SB-Mid-client-valid-key',
                'midtrans_expiry_minutes' => 1441,
            ])
            ->call('save')
            ->assertHasFormErrors(['midtrans_expiry_minutes']);
    }
}
