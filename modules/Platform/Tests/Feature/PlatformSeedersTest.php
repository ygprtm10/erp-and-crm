<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Database\Seeders\TenantDemoSeeder;
use Modules\Platform\Enums\BusinessType;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransDisplayMode;
use Modules\Platform\Enums\MidtransEnvironment;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\PaymentGatewayMode;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Models\PlatformPaymentSetting;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Services\PlatformPaymentSettingService;
use Tests\TestCase;

/**
 * Feature tests verifying Platform 10-industry seeders, manual payment methods, idempotency, and dual-panel isolation.
 */
class PlatformSeedersTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure DatabaseSeeder populates Super Admin, 9 modules, 10 bundles, and all 10 industry demo tenants.
     */
    public function test_database_seeder_creates_complete_platform_catalog_and_ten_demo_tenants(): void
    {
        /** Act by executing the root DatabaseSeeder. */
        $this->seed(DatabaseSeeder::class);

        /** Assert Super Admin, 10 modules, and 10 bundles exist with expected attributes. */
        $admin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $this->assertTrue($admin->is_super_admin);
        $this->assertTrue(Hash::check('password', $admin->password));

        $this->assertSame(10, SaasModule::query()->count());
        $qrOrder = SaasModule::query()->where('slug', 'qr_order')->firstOrFail();
        $this->assertSame(['pos'], $qrOrder->required_modules);

        $inventory = SaasModule::query()->where('slug', 'inventory')->firstOrFail();
        $this->assertSame('Inventori & Stok', $inventory->name);
        $this->assertSame('79000.0000', $inventory->monthly_price);
        $this->assertNull($inventory->required_modules);

        $expectedBundles = [
            'paket-warung-retail' => ['pos', 'inventory', 'accounting'],
            'paket-kafe-fnb' => ['pos', 'qr_order', 'inventory', 'accounting', 'web', 'hris'],
            'paket-laundry' => ['laundry', 'pos', 'accounting', 'web'],
            'paket-gym-fitness' => ['membership', 'accounting', 'web'],
            'paket-kost-properti' => ['membership', 'accounting', 'web'],
            'paket-bimbel-kursus' => ['membership', 'hris', 'kpi', 'accounting', 'web'],
            'paket-kantoran-hris' => ['hris', 'iot', 'kpi', 'accounting'],
            'paket-jasa-agensi' => ['inventory', 'accounting', 'web', 'hris', 'kpi'],
            'paket-salon-barbershop' => ['pos', 'inventory', 'membership', 'hris', 'kpi', 'accounting', 'web'],
            'paket-all-in-one' => ['accounting', 'inventory', 'pos', 'qr_order', 'hris', 'kpi', 'iot', 'membership', 'laundry', 'web'],
        ];

        $this->assertSame(10, SaasBundle::query()->count());
        $modulesById = SaasModule::query()->pluck('slug', 'id');

        foreach ($expectedBundles as $bundleSlug => $expectedModuleSlugs) {
            $bundle = SaasBundle::query()->where('slug', $bundleSlug)->firstOrFail();
            $this->assertTrue($bundle->is_active);
            $actualSlugs = array_map(
                static fn (int $id): string => (string) $modulesById->get($id),
                $bundle->module_ids ?? [],
            );
            $this->assertEqualsCanonicalizing($expectedModuleSlugs, $actualSlugs, "Bundle [{$bundleSlug}] mismatch.");
        }

        /** Assert all 10 demo companies, settings (6 manual_only, 4 own_midtrans), manual methods, and exact module matrices. */
        $expectedTenants = [
            'toko-maju' => ['email' => 'owner@test.com', 'business_type' => BusinessType::Retail, 'gateway' => PaymentGatewayMode::ManualOnly, 'pph21' => false, 'modules' => ['pos', 'inventory', 'accounting']],
            'gym-sehat' => ['email' => 'owner2@test.com', 'business_type' => BusinessType::Gym, 'gateway' => PaymentGatewayMode::OwnMidtrans, 'pph21' => false, 'modules' => ['membership', 'accounting', 'web']],
            'kilat-laundry' => ['email' => 'laundry@test.com', 'business_type' => BusinessType::Laundry, 'gateway' => PaymentGatewayMode::ManualOnly, 'pph21' => false, 'modules' => ['laundry', 'pos', 'accounting', 'web']],
            'kost-harmoni' => ['email' => 'kost@test.com', 'business_type' => BusinessType::Kost, 'gateway' => PaymentGatewayMode::ManualOnly, 'pph21' => false, 'modules' => ['membership', 'accounting', 'web']],
            'bimbel-cerdas' => ['email' => 'bimbel@test.com', 'business_type' => BusinessType::Bimbel, 'gateway' => PaymentGatewayMode::OwnMidtrans, 'pph21' => false, 'modules' => ['membership', 'hris', 'kpi', 'accounting', 'web']],
            'sinergi-karya' => ['email' => 'office@test.com', 'business_type' => BusinessType::Office, 'gateway' => PaymentGatewayMode::OwnMidtrans, 'pph21' => true, 'modules' => ['hris', 'iot', 'kpi', 'accounting']],
            'prima-service' => ['email' => 'jasa@test.com', 'business_type' => BusinessType::Service, 'gateway' => PaymentGatewayMode::ManualOnly, 'pph21' => false, 'modules' => ['inventory', 'accounting', 'web', 'hris', 'kpi']],
            'kopi-nusantara' => ['email' => 'cafe@test.com', 'business_type' => BusinessType::Fnb, 'gateway' => PaymentGatewayMode::ManualOnly, 'pph21' => false, 'modules' => ['pos', 'qr_order', 'inventory', 'accounting', 'web', 'hris']],
            'gaya-studio' => ['email' => 'salon@test.com', 'business_type' => BusinessType::Retail, 'gateway' => PaymentGatewayMode::ManualOnly, 'pph21' => false, 'modules' => ['pos', 'inventory', 'membership', 'hris', 'kpi', 'accounting', 'web']],
            'nusantara-group' => ['email' => 'enterprise@test.com', 'business_type' => BusinessType::Hybrid, 'gateway' => PaymentGatewayMode::OwnMidtrans, 'pph21' => false, 'modules' => ['accounting', 'inventory', 'pos', 'qr_order', 'hris', 'kpi', 'iot', 'membership', 'laundry', 'web']],
        ];

        $this->assertSame(10, Company::query()->count());
        $this->assertSame(11, User::query()->count());

        $allModuleSlugs = SaasModule::query()->pluck('slug')->all();

        foreach ($expectedTenants as $slug => $expectation) {
            $company = Company::query()->where('slug', $slug)->firstOrFail();
            $this->assertSame($expectation['business_type'], $company->business_type, "BusinessType mismatch for [{$slug}].");
            $user = User::query()->where('email', $expectation['email'])->firstOrFail();
            $this->assertFalse($user->is_super_admin);
            $this->assertTrue(Hash::check('password', $user->password));

            $settings = CompanySetting::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->firstOrFail();

            $this->assertSame($expectation['gateway'], $settings->payment_gateway_mode);
            $this->assertSame($expectation['pph21'], $settings->enable_pph21);
            $this->assertSame($expectation['pph21'], $settings->enable_bpjs_kesehatan);
            $this->assertSame($expectation['pph21'], $settings->enable_bpjs_ketenagakerjaan);

            /** Assert every demo tenant has 1 active bank_transfer and 1 active qris_static receiving method. */
            $methods = CompanyBankAccount::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->get();
            $this->assertCount(2, $methods);
            $this->assertTrue($methods->contains(static fn (CompanyBankAccount $m): bool => $m->type === ManualPaymentMethodType::BankTransfer && $m->is_active));
            $this->assertTrue($methods->contains(static fn (CompanyBankAccount $m): bool => $m->type === ManualPaymentMethodType::QrisStatic && $m->is_active));

            foreach ($allModuleSlugs as $moduleSlug) {
                $shouldBeActive = in_array($moduleSlug, $expectation['modules'], true);
                $this->assertSame(
                    $shouldBeActive,
                    $company->hasActiveModule($moduleSlug),
                    "Module [{$moduleSlug}] state mismatch for [{$slug}].",
                );
            }
        }
    }

    /**
     * Ensure running all Platform seeders twice in succession creates zero duplicate rows and cleans stale modules.
     */
    public function test_database_seeder_is_idempotent_and_cleans_stale_entitlements(): void
    {
        /** Act by executing the full database seeder, adding a stale module on Toko Maju, and re-seeding. */
        $this->seed(DatabaseSeeder::class);

        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $staleIot = SaasModule::query()->where('slug', 'iot')->firstOrFail();
        app(ActivateCompanyModulesAction::class)->execute($tokoMaju, [$staleIot->getKey()]);
        $this->assertTrue($tokoMaju->hasActiveModule('iot'));

        $this->seed(DatabaseSeeder::class);
        $this->seed(TenantDemoSeeder::class);

        /** Assert exact row counts with no duplicates and stale module removed. */
        $this->assertFalse($tokoMaju->refresh()->hasActiveModule('iot'));
        $this->assertSame(11, User::query()->count());
        $this->assertSame(10, Company::query()->count());
        $this->assertSame(10, SaasModule::query()->count());
        $this->assertSame(10, SaasBundle::query()->count());
        $this->assertSame(10, CompanySetting::query()->withoutGlobalScope('company')->count());
        $this->assertSame(20, CompanyBankAccount::query()->withoutGlobalScope('company')->count());
        $this->assertSame(50, CompanyModule::query()->withoutGlobalScope('company')->count());
    }

    /**
     * Ensure TenantDemoSeeder is skipped when running outside local and testing environments.
     */
    public function test_database_seeder_skips_demo_tenants_in_production_environment(): void
    {
        /** Arrange simulated production environment. */
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            /** Act by running DatabaseSeeder in production mode with --force. */
            $this->artisan('db:seed', ['--force' => true])->assertSuccessful();
        } finally {
            $this->app['env'] = $originalEnv;
        }

        /** Assert Super Admin and global catalogs are seeded while demo tenants are excluded. */
        $this->assertSame(1, User::query()->count());
        $this->assertSame(0, Company::query()->count());
        $this->assertSame(10, SaasModule::query()->count());
        $this->assertSame(10, SaasBundle::query()->count());
    }

    /**
     * Ensure seeded accounts respect /backoffice authorization and strict /app tenant isolation across all 10 tenants.
     */
    public function test_seeded_users_enforce_backoffice_and_tenant_panel_isolation(): void
    {
        /** Arrange seeded users and companies. */
        $this->seed(DatabaseSeeder::class);

        $admin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $appPanel = Filament::getPanel('app');

        $tenantUserMap = [
            'owner@test.com' => 'toko-maju',
            'owner2@test.com' => 'gym-sehat',
            'laundry@test.com' => 'kilat-laundry',
            'kost@test.com' => 'kost-harmoni',
            'bimbel@test.com' => 'bimbel-cerdas',
            'office@test.com' => 'sinergi-karya',
            'jasa@test.com' => 'prima-service',
            'cafe@test.com' => 'kopi-nusantara',
            'salon@test.com' => 'gaya-studio',
            'enterprise@test.com' => 'nusantara-group',
        ];

        /** Assert Super Admin accesses /backoffice. */
        $this->actingAs($admin)->get('/backoffice')->assertOk();
        $this->flushSession();

        foreach ($tenantUserMap as $email => $slug) {
            $user = User::query()->where('email', $email)->firstOrFail();
            $this->assertSame([$slug], $user->getTenants($appPanel)->pluck('slug')->all());
        }

        /** Spot-check HTTP tenant boundary enforcement across distinct tenant owners. */
        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $officeOwner = User::query()->where('email', 'office@test.com')->firstOrFail();

        $this->actingAs($owner1)->get('/backoffice')->assertForbidden();
        $this->actingAs($owner1)->get('/app/toko-maju')->assertOk();
        $this->actingAs($owner1)->get('/app/sinergi-karya')->assertNotFound();
        $this->flushSession();

        $this->actingAs($officeOwner)->get('/backoffice')->assertForbidden();
        $this->actingAs($officeOwner)->get('/app/sinergi-karya')->assertOk();
        $this->actingAs($officeOwner)->get('/app/toko-maju')->assertNotFound();
    }

    /**
     * Ensure DatabaseSeeder never runs LocalPlatformMidtransSeeder in testing and verify encrypted seeding integrity.
     */
    public function test_database_seeder_skips_local_platform_midtrans_seeder_in_testing_and_encryption_works(): void
    {
        /** Arrange testing environment and run root DatabaseSeeder. */
        $this->assertSame('testing', $this->app['env']);
        $this->seed(DatabaseSeeder::class);

        /** Assert platform_payment_settings was NOT populated automatically during testing seed. */
        $this->assertSame(0, PlatformPaymentSetting::query()->count());

        /** Act by invoking PlatformPaymentSettingService::updateSettings() as used by the local seeder. */
        $seeded = app(PlatformPaymentSettingService::class)->updateSettings([
            'is_enabled' => true,
            'environment' => MidtransEnvironment::Sandbox,
            'merchant_id' => 'LOCAL-MERCHANT-01',
            'client_key' => 'SB-Mid-client-local-seeder',
            'server_key' => 'SB-Mid-server-local-seeder',
            'payment_display_mode' => MidtransDisplayMode::Both,
            'default_payment_mode' => MidtransPaymentMode::Snap,
            'enabled_core_channels' => MidtransCoreChannel::values(),
        ]);

        /** Assert credentials are encrypted in raw DB storage while decrypted cleanly by the model/service. */
        $rawRow = DB::table('platform_payment_settings')->where('id', $seeded->getKey())->first();
        $this->assertNotNull($rawRow);
        $this->assertNotSame('SB-Mid-server-local-seeder', $rawRow->server_key);
        $this->assertNotSame('SB-Mid-client-local-seeder', $rawRow->client_key);

        $resolved = app(PlatformPaymentSettingService::class)->resolveActiveConfig();
        $this->assertTrue($resolved['is_enabled']);
        $this->assertSame('LOCAL-MERCHANT-01', $resolved['merchant_id']);
        $this->assertSame('SB-Mid-server-local-seeder', $resolved['server_key']);
        $this->assertSame('SB-Mid-client-local-seeder', $resolved['client_key']);
    }
}
