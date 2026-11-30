<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Unit;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransDisplayMode;
use Modules\Platform\Enums\MidtransEnvironment;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Models\PlatformPaymentSetting;
use Modules\Platform\Services\PlatformPaymentSettingService;
use Tests\TestCase;

/**
 * Unit tests verifying encryption, secret preservation, cache invalidation, config fallback, and connection probes.
 */
class PlatformPaymentSettingServiceTest extends TestCase
{
    use RefreshDatabase;

    private PlatformPaymentSettingService $service;

    /**
     * Resolve PlatformPaymentSettingService before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(PlatformPaymentSettingService::class);
    }

    /**
     * Ensure client_key and server_key are encrypted at rest in DB, hidden from serialization, and preserved on blank edit.
     */
    public function test_encrypts_keys_at_rest_and_preserves_existing_keys_when_blank_submitted(): void
    {
        /** Arrange a Super Admin user and initial Midtrans credentials. */
        $admin = User::factory()->superAdmin()->create();

        $saved = $this->service->updateSettings([
            'is_enabled' => true,
            'environment' => MidtransEnvironment::Sandbox->value,
            'merchant_id' => 'M-PLAT-001',
            'client_key' => 'SB-Mid-client-secret-001',
            'server_key' => 'SB-Mid-server-secret-001',
            'payment_display_mode' => MidtransDisplayMode::Both->value,
            'default_payment_mode' => MidtransPaymentMode::CoreApi->value,
            'enabled_core_channels' => [MidtransCoreChannel::Qris->value, MidtransCoreChannel::BcaVa->value],
        ], $admin->getKey());

        /** Assert raw database columns store ciphertext instead of plaintext secrets. */
        $rawRow = DB::table('platform_payment_settings')->where('id', $saved->getKey())->first();
        $this->assertNotNull($rawRow);
        $this->assertNotSame('SB-Mid-server-secret-001', $rawRow->server_key);
        $this->assertNotSame('SB-Mid-client-secret-001', $rawRow->client_key);

        /** Assert model decrypts secrets while hiding them from toArray() serialization. */
        $this->assertSame('SB-Mid-server-secret-001', $saved->server_key);
        $this->assertSame('SB-Mid-client-secret-001', $saved->client_key);
        $this->assertArrayNotHasKey('server_key', $saved->toArray());
        $this->assertArrayNotHasKey('client_key', $saved->toArray());
        $this->assertSame($admin->getKey(), $saved->updated_by);

        /** Update non-secret fields with empty client_key/server_key and assert existing keys remain intact. */
        $edited = $this->service->updateSettings([
            'environment' => MidtransEnvironment::Production->value,
            'merchant_id' => 'M-PLAT-002',
            'client_key' => '',
            'server_key' => null,
        ], $admin->getKey());

        $this->assertSame(1, PlatformPaymentSetting::query()->count());
        $this->assertSame('SB-Mid-server-secret-001', $edited->server_key);
        $this->assertSame('SB-Mid-client-secret-001', $edited->client_key);
        $this->assertSame(MidtransEnvironment::Production, $edited->environment);

        /** Explicitly clear server_key when clear_server_key=true. */
        $cleared = $this->service->updateSettings([
            'clear_server_key' => true,
        ], $admin->getKey());

        $this->assertNull($cleared->server_key);
        $this->assertSame('SB-Mid-client-secret-001', $cleared->client_key);
    }

    /**
     * Ensure resolveActiveConfig falls back to config('services.midtrans') when DB is empty and prioritizes DB once configured.
     */
    public function test_resolve_active_config_prioritizes_database_over_config_and_invalidates_cache(): void
    {
        /** Arrange config/services.php values with empty platform_payment_settings table. */
        config([
            'services.midtrans.is_production' => false,
            'services.midtrans.merchant_id' => 'ENV-M-01',
            'services.midtrans.client_key' => 'SB-Mid-client-env',
            'services.midtrans.server_key' => 'SB-Mid-server-env',
        ]);

        $fallbackConfig = $this->service->resolveActiveConfig();
        $this->assertTrue($fallbackConfig['is_enabled']);
        $this->assertSame('sandbox', $fallbackConfig['environment']);
        $this->assertSame('SB-Mid-server-env', $fallbackConfig['server_key']);
        $this->assertSame('https://app.sandbox.midtrans.com/snap/snap.js', $fallbackConfig['snap_js_url']);

        /** Act by saving database settings and verifying cache automatically reflects DB values. */
        $this->service->updateSettings([
            'is_enabled' => true,
            'environment' => 'production',
            'merchant_id' => 'DB-M-02',
            'client_key' => 'Mid-client-db',
            'server_key' => 'Mid-server-db',
            'payment_display_mode' => 'core_api',
            'default_payment_mode' => 'core_api',
            'enabled_core_channels' => ['qris', 'permata_va'],
        ]);

        $dbConfig = $this->service->resolveActiveConfig();
        $this->assertTrue($dbConfig['is_production']);
        $this->assertSame('production', $dbConfig['environment']);
        $this->assertSame('DB-M-02', $dbConfig['merchant_id']);
        $this->assertSame('Mid-server-db', $dbConfig['server_key']);
        $this->assertSame('https://app.midtrans.com/snap/v1', $dbConfig['snap_base_url']);
        $this->assertSame('https://api.midtrans.com/v2', $dbConfig['core_api_base_url']);
        $this->assertSame('https://app.midtrans.com/snap/snap.js', $dbConfig['snap_js_url']);
        $this->assertSame('core_api', $dbConfig['payment_display_mode']);
        $this->assertSame('core_api', $dbConfig['default_payment_mode']);
        $this->assertSame(['qris', 'permata_va'], $dbConfig['enabled_core_channels']);
    }

    /**
     * Ensure testConnection treats HTTP 404 from Midtrans status probe as valid auth and HTTP 401 as invalid.
     */
    public function test_connection_probe_interprets_404_as_valid_and_401_as_invalid(): void
    {
        /** Arrange saved DB settings and fake Midtrans status endpoints. */
        $this->service->updateSettings([
            'is_enabled' => true,
            'environment' => 'sandbox',
            'server_key' => 'SB-Mid-server-valid-probe',
        ]);

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/PING-CHECK-CONNECTION/status' => Http::response([
                'status_code' => '404',
                'status_message' => "Transaction doesn't exist.",
            ], 404),
            'https://api.midtrans.com/v2/PING-CHECK-CONNECTION/status' => Http::response([
                'status_code' => '401',
                'status_message' => 'Access denied due to unauthorized transaction',
            ], 401),
        ]);

        $validResult = $this->service->testConnection();
        $this->assertTrue($validResult['connected']);
        $this->assertSame(404, $validResult['status_code']);
        $this->assertSame('sandbox', $validResult['environment']);

        $invalidResult = $this->service->testConnection('Mid-server-wrong-key', MidtransEnvironment::Production);
        $this->assertFalse($invalidResult['connected']);
        $this->assertSame(401, $invalidResult['status_code']);
        $this->assertSame('production', $invalidResult['environment']);

        Http::assertSent(static fn (HttpClientRequest $req): bool => $req->url() === 'https://api.sandbox.midtrans.com/v2/PING-CHECK-CONNECTION/status'
            && $req->hasHeader('Authorization', 'Basic '.base64_encode('SB-Mid-server-valid-probe:')));
    }

    /**
     * Ensure unsupported Core API channels are rejected cleanly.
     */
    public function test_rejects_unsupported_core_channels(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->updateSettings(['enabled_core_channels' => ['invalid_channel']]);
    }
}
