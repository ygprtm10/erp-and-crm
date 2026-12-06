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
 * Feature tests verifying Kledo-aligned Platform seeders, 3 demo tenants, idempotency, and dual-panel isolation.
 */
class PlatformSeedersTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure DatabaseSeeder populates Super Admin, 3 Kledo modules, 3 bundles, and 3 demo tenants.
     */
    public function test_database_seeder_creates_complete_kledo_catalog_and_three_demo_tenants(): void
    {
        /** Act by executing the root DatabaseSeeder. */
        $this->seed(DatabaseSeeder::class);

        /** Assert Super Admin, 3 Kledo modules, and 3 bundles exist with expected attributes. */
        $admin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $this->assertTrue($admin->is_super_admin);
        $this->assertTrue(Hash::check('password', $admin->password));

        $this->assertSame(3, SaasModule::query()->count());
        $this->assertEqualsCanonicalizing(
            ['accounting', 'inventory', 'pos'],
            SaasModule::query()->pluck('slug')->all(),
        );

        $inventory = SaasModule::query()->where('slug', 'inventory')->firstOrFail();
        $this->assertSame('Inventori & Stok Gudang', $inventory->name);
        $this->assertSame('79000.0000', $inventory->monthly_price);
        $this->assertNull($inventory->required_modules);

        $expectedBundles = [
            'starter' => [],
            'pro' => ['accounting', 'inventory'],
            'elite' => ['accounting', 'inventory', 'pos'],
        ];

        $this->assertSame(3, SaasBundle::query()->count());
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

        /** Assert all 3 demo companies, BYOG/manual settings, manual payment methods, and exact module matrices. */
        $expectedTenants = [
            'rusunawa-sejahtera' => [
                'email' => 'rusunawa@test.com',
                'gateway' => PaymentGatewayMode::OwnMidtrans,
                'modules' => ['accounting', 'inventory', 'pos'],
            ],
            'toko-maju' => [
                'email' => 'owner@test.com',
                'gateway' => PaymentGatewayMode::OwnMidtrans,
                'modules' => ['accounting', 'inventory', 'pos'],
            ],
            'cv-mandiri-jasa' => [
                'email' => 'jasa@test.com',
                'gateway' => PaymentGatewayMode::ManualOnly,
                'modules' => ['accounting', 'inventory'],
            ],
        ];

        $this->assertSame(3, Company::query()->count());
        $this->assertSame(4, User::query()->count());

        $allModuleSlugs = SaasModule::query()->pluck('slug')->all();

        foreach ($expectedTenants as $slug => $expectation) {
            $company = Company::query()->where('slug', $slug)->firstOrFail();
            $user = User::query()->where('email', $expectation['email'])->firstOrFail();
            $this->assertFalse($user->is_super_admin);
            $this->assertTrue(Hash::check('password', $user->password));

            $settings = CompanySetting::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->firstOrFail();
            $this->assertSame($expectation['gateway'], $settings->payment_gateway_mode);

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
        /** Act by executing the full database seeder, adding a stale module on CV Mandiri Jasa, and re-seeding. */
        $this->seed(DatabaseSeeder::class);

        $cvMandiri = Company::query()->where('slug', 'cv-mandiri-jasa')->firstOrFail();
        $posModule = SaasModule::query()->where('slug', 'pos')->firstOrFail();
        app(ActivateCompanyModulesAction::class)->execute($cvMandiri, [$posModule->getKey()]);
        $this->assertTrue($cvMandiri->hasActiveModule('pos'));

        $this->seed(DatabaseSeeder::class);
        $this->seed(TenantDemoSeeder::class);

        /** Assert exact row counts with no duplicates and stale module removed. */
        $this->assertFalse($cvMandiri->refresh()->hasActiveModule('pos'));
        $this->assertSame(4, User::query()->count());
        $this->assertSame(3, Company::query()->count());
        $this->assertSame(3, SaasModule::query()->count());
        $this->assertSame(3, SaasBundle::query()->count());
        $this->assertSame(3, CompanySetting::query()->withoutGlobalScope('company')->count());
        $this->assertSame(6, CompanyBankAccount::query()->withoutGlobalScope('company')->count());
        $this->assertSame(8, CompanyModule::query()->withoutGlobalScope('company')->count());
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
        $this->assertSame(3, SaasModule::query()->count());
        $this->assertSame(3, SaasBundle::query()->count());
    }

    /**
     * Ensure seeded accounts respect /backoffice authorization and strict /app tenant isolation across all 3 tenants.
     */
    public function test_seeded_users_enforce_backoffice_and_tenant_panel_isolation(): void
    {
        /** Arrange seeded users and companies. */
        $this->seed(DatabaseSeeder::class);

        $admin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $appPanel = Filament::getPanel('app');

        $tenantUserMap = [
            'rusunawa@test.com' => 'rusunawa-sejahtera',
            'owner@test.com' => 'toko-maju',
            'jasa@test.com' => 'cv-mandiri-jasa',
        ];

        /** Assert Super Admin accesses /backoffice. */
        $this->actingAs($admin)->get('/backoffice')->assertOk();
        $this->flushSession();

        foreach ($tenantUserMap as $email => $slug) {
            $user = User::query()->where('email', $email)->firstOrFail();
            $this->assertSame([$slug], $user->getTenants($appPanel)->pluck('slug')->all());
        }

        /** Spot-check HTTP tenant boundary enforcement across distinct tenant owners. */
        $rusunawaOwner = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $jasaOwner = User::query()->where('email', 'jasa@test.com')->firstOrFail();

        $this->actingAs($rusunawaOwner)->get('/backoffice')->assertForbidden();
        $this->actingAs($rusunawaOwner)->get('/app/rusunawa-sejahtera')->assertOk();
        $this->actingAs($rusunawaOwner)->get('/app/cv-mandiri-jasa')->assertNotFound();
        $this->flushSession();

        $this->actingAs($jasaOwner)->get('/backoffice')->assertForbidden();
        $this->actingAs($jasaOwner)->get('/app/cv-mandiri-jasa')->assertOk();
        $this->actingAs($jasaOwner)->get('/app/rusunawa-sejahtera')->assertNotFound();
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
