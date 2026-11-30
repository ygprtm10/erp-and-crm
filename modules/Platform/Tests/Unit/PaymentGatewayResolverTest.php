<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Unit;

use App\Models\Company;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Platform\Enums\GatewayOwner;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransDisplayMode;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\PaymentGatewayMode;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Services\PaymentGatewayResolver;
use Modules\Platform\Services\PlatformPaymentSettingService;
use Tests\TestCase;

/**
 * Unit tests verifying strict BYOG Midtrans credential resolution and Zero Fund Holding isolation in PaymentGatewayResolver.
 */
class PaymentGatewayResolverTest extends TestCase
{
    use RefreshDatabase;

    private PaymentGatewayResolver $resolver;

    /**
     * Set up default Platform Midtrans configuration (SaaS billing only) and resolver instance.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.midtrans', [
            'is_production' => false,
            'merchant_id' => 'PLAT-M-001',
            'server_key' => 'SB-Mid-server-platform-secret',
            'client_key' => 'SB-Mid-client-platform-public',
        ]);

        $this->resolver = app(PaymentGatewayResolver::class);
    }

    /**
     * Clear any active Filament tenant after each test.
     */
    protected function tearDown(): void
    {
        Filament::setTenant(null);

        parent::tearDown();
    }

    /**
     * Ensure companies without settings or configured for manual_only NEVER fall back to Platform Server Key.
     */
    public function test_never_falls_back_to_platform_keys_for_manual_only_or_unconfigured_tenants(): void
    {
        /** Arrange Platform settings enabled in DB and a tenant with no settings (or manual_only). */
        app(PlatformPaymentSettingService::class)->updateSettings([
            'is_enabled' => true,
            'environment' => 'sandbox',
            'merchant_id' => 'PLAT-DB-01',
            'client_key' => 'SB-Mid-client-platform-db',
            'server_key' => 'SB-Mid-server-platform-db',
        ]);

        $company = Company::factory()->create();

        /** Assert resolving for tenant customer orders throws DomainException instead of returning Platform keys. */
        try {
            $this->resolver->resolveForCompany($company);
            $this->fail('Expected DomainException when company has no own_midtrans settings.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('own_midtrans', $exception->getMessage());
        }

        CompanySetting::query()->create([
            'company_id' => $company->getKey(),
            'payment_gateway_mode' => PaymentGatewayMode::ManualOnly,
        ]);

        $this->expectException(DomainException::class);
        $this->resolver->resolveForCompany($company);
    }

    /**
     * Ensure companies configured for own_midtrans resolve decrypted tenant credentials regardless of active Filament tenant.
     */
    public function test_resolves_tenant_credentials_when_own_midtrans_is_enabled(): void
    {
        /** Arrange a target company with own_midtrans and an unrelated active Filament tenant. */
        $targetCompany = Company::factory()->create();
        $otherCompany = Company::factory()->create();

        CompanySetting::query()->create([
            'company_id' => $targetCompany->getKey(),
            'payment_gateway_mode' => PaymentGatewayMode::OwnMidtrans,
            'midtrans_is_production' => true,
            'midtrans_merchant_id' => 'TENANT-M-999',
            'midtrans_server_key' => 'Mid-server-tenant-secret',
            'midtrans_client_key' => 'Mid-client-tenant-public',
            'midtrans_enabled_core_channels' => [MidtransCoreChannel::Qris->value],
        ]);

        Filament::setTenant($otherCompany, isQuiet: true);

        /** Act by resolving credentials for the target company and for platform subscription. */
        $tenantCredentials = $this->resolver->resolveForCompany($targetCompany);
        $byogConfig = $this->resolver->resolveTenantByogConfig($targetCompany);
        $subscriptionCredentials = $this->resolver->resolveForPlatformSubscription();

        /** Assert customer payments use tenant keys while SaaS subscriptions still use Platform keys. */
        $this->assertSame(GatewayOwner::Tenant, $tenantCredentials->gatewayOwner);
        $this->assertTrue($tenantCredentials->isProduction);
        $this->assertSame('TENANT-M-999', $tenantCredentials->merchantId);
        $this->assertSame('Mid-server-tenant-secret', $tenantCredentials->serverKey);
        $this->assertSame('Mid-client-tenant-public', $tenantCredentials->clientKey);

        $this->assertTrue($byogConfig['is_own_midtrans']);
        $this->assertSame(MidtransPaymentMode::Snap, $byogConfig['payment_mode']);
        $this->assertSame(['qris'], $byogConfig['enabled_channels']);

        $this->assertSame(GatewayOwner::Platform, $subscriptionCredentials->gatewayOwner);
        $this->assertSame('SB-Mid-server-platform-secret', $subscriptionCredentials->serverKey);
    }

    /**
     * Ensure own_midtrans without complete credentials fails loudly with a DomainException and never falls back to Platform keys.
     */
    public function test_throws_domain_exception_when_own_midtrans_keys_are_missing(): void
    {
        /** Arrange a company set to own_midtrans without server/client keys. */
        $company = Company::factory()->create();

        CompanySetting::query()->create([
            'company_id' => $company->getKey(),
            'payment_gateway_mode' => PaymentGatewayMode::OwnMidtrans,
            'midtrans_server_key' => null,
            'midtrans_client_key' => '',
        ]);

        /** Expect a DomainException rejecting incomplete tenant gateway configuration. */
        $this->expectException(DomainException::class);

        $this->resolver->resolveForCompany($company);
    }

    /**
     * Ensure missing Platform Midtrans configuration throws a DomainException for SaaS subscriptions.
     */
    public function test_throws_exception_when_platform_midtrans_config_is_missing(): void
    {
        /** Arrange empty Platform Midtrans server key configuration. */
        config()->set('services.midtrans.server_key', '');

        /** Expect a DomainException preventing silent misconfiguration. */
        $this->expectException(DomainException::class);

        $this->resolver->resolveForPlatformSubscription();
    }

    /**
     * Ensure database platform_payment_settings take priority over config and enforce disabled guard for SaaS billing.
     */
    public function test_database_settings_override_config_for_saas_subscriptions(): void
    {
        /** Arrange database Platform payment settings with distinct credentials. */
        $settingService = app(PlatformPaymentSettingService::class);
        $settingService->updateSettings([
            'is_enabled' => true,
            'environment' => 'production',
            'merchant_id' => 'DB-MERCHANT-99',
            'client_key' => 'Mid-client-from-db',
            'server_key' => 'Mid-server-from-db',
        ]);

        $credentials = $this->resolver->resolveForPlatformSubscription();

        $this->assertSame(GatewayOwner::Platform, $credentials->gatewayOwner);
        $this->assertTrue($credentials->isProduction);
        $this->assertSame('DB-MERCHANT-99', $credentials->merchantId);
        $this->assertSame('Mid-server-from-db', $credentials->serverKey);
        $this->assertSame('Mid-client-from-db', $credentials->clientKey);

        /** Disable Platform Midtrans in database and assert DomainException is thrown. */
        $settingService->updateSettings(['is_enabled' => false]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('disabled');

        $this->resolver->resolveForPlatformSubscription();
    }
}
