<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransDisplayMode;
use Modules\Platform\Enums\MidtransEnvironment;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Filament\Admin\Pages\PlatformPaymentSettingsPage;
use Modules\Platform\Models\PlatformPaymentSetting;
use Modules\Platform\Services\PlatformPaymentSettingService;
use Tests\TestCase;

/**
 * Feature tests verifying Backoffice PlatformPaymentSettingsPage authorization, persistence, secret masking, and connection testing.
 */
class PlatformPaymentSettingsPageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure Super Admin can open, save encrypted settings, keep secrets hidden in Livewire state, and test Midtrans connection.
     */
    public function test_super_admin_can_save_settings_and_test_midtrans_connection(): void
    {
        /** Arrange a Super Admin user and fake Midtrans PING-CHECK-CONNECTION status responses. */
        $superAdmin = User::factory()->superAdmin()->create();

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/PING-CHECK-CONNECTION/status' => Http::sequence()
                ->push(['status_code' => '404', 'status_message' => "Transaction doesn't exist."], 404)
                ->push(['status_code' => '401', 'status_message' => 'Access denied'], 401),
        ]);

        $this->actingAs($superAdmin);

        $pageUrl = PlatformPaymentSettingsPage::getUrl(panel: 'admin');

        $this->get($pageUrl)
            ->assertOk()
            ->assertSee('/api/v1/platform/webhooks/midtrans')
            ->assertDontSee('/api/v1/transaction/webhooks/midtrans');

        /** Act 1: Save Platform Midtrans settings via Livewire form. */
        $component = Livewire::test(PlatformPaymentSettingsPage::class)
            ->fillForm([
                'is_enabled' => true,
                'environment' => MidtransEnvironment::Sandbox->value,
                'merchant_id' => 'M-BACKOFFICE-01',
                'client_key' => 'SB-Mid-client-backoffice-01',
                'server_key' => 'SB-Mid-server-backoffice-01',
                'payment_display_mode' => MidtransDisplayMode::Both->value,
                'default_payment_mode' => MidtransPaymentMode::CoreApi->value,
                'enabled_core_channels' => [
                    MidtransCoreChannel::Qris->value,
                    MidtransCoreChannel::BcaVa->value,
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Pengaturan Midtrans Platform berhasil disimpan.');

        /** Assert plaintext server_key & client_key are NOT retained in Livewire component state or rendered HTML. */
        $component
            ->assertSet('data.server_key', null)
            ->assertSet('data.client_key', null)
            ->assertSet('hasSavedServerKey', true)
            ->assertSet('hasSavedClientKey', true)
            ->assertDontSee('SB-Mid-server-backoffice-01');

        /** Assert database stores encrypted secrets and decrypts accurately through the model/service. */
        $rawRow = DB::table('platform_payment_settings')->first();
        $this->assertNotNull($rawRow);
        $this->assertNotSame('SB-Mid-server-backoffice-01', $rawRow->server_key);

        $saved = app(PlatformPaymentSettingService::class)->getSettings();
        $this->assertTrue($saved->is_enabled);
        $this->assertSame('M-BACKOFFICE-01', $saved->merchant_id);
        $this->assertSame('SB-Mid-server-backoffice-01', $saved->server_key);
        $this->assertSame('SB-Mid-client-backoffice-01', $saved->client_key);
        $this->assertSame(['qris', 'bca_va'], $saved->enabled_core_channels);

        /** Re-mount page and confirm saved keys are still never exposed into Livewire form data. */
        Livewire::test(PlatformPaymentSettingsPage::class)
            ->assertSet('data.server_key', null)
            ->assertSet('data.client_key', null)
            ->assertSet('hasSavedServerKey', true)
            ->assertDontSee('SB-Mid-server-backoffice-01');

        /** Act 2: Run testConnection header action for 404 (valid) and 401 (invalid). */
        $component
            ->callAction('testConnection')
            ->assertNotified('Terhubung ke Midtrans SANDBOX');

        $component
            ->callAction('testConnection')
            ->assertNotified('Koneksi Midtrans SANDBOX Gagal');
    }

    /**
     * Ensure non-super-admin tenant users are forbidden from opening Backoffice Midtrans settings.
     */
    public function test_regular_tenant_user_cannot_access_platform_payment_settings_page(): void
    {
        $regularUser = User::factory()->create();

        $this->actingAs($regularUser)
            ->get(PlatformPaymentSettingsPage::getUrl(panel: 'admin'))
            ->assertForbidden();

        $this->assertSame(0, PlatformPaymentSetting::query()->count());
    }
}
