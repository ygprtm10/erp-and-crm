<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Platform\Enums\WhatsAppEventType;
use Modules\Platform\Enums\WhatsAppLogStatus;
use Modules\Platform\Filament\Tenant\Pages\CompanySettingsPage;
use Modules\Platform\Filament\Tenant\Resources\WhatsAppLogResource\Pages\ListWhatsAppLogs;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Models\WhatsAppNotificationLog;
use Tests\TestCase;

/**
 * Feature tests verifying cross-tenant isolation on WhatsAppLogResource, resend action, and Fonnte test action.
 */
class WhatsAppFilamentUiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure WhatsAppLogResource isolates logs per tenant and supports resending failed messages.
     */
    public function test_whatsapp_log_resource_isolates_tenants_and_resends_failed_messages(): void
    {
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response([
                'status' => true,
                'detail' => 'resent ok',
            ], 200),
        ]);

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();
        $otherTenant = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();

        $tokoSettings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->firstOrFail();

        $tokoSettings->update(['fonnte_token' => 'fonnte-toko-resend']);

        $tokoFailedLog = WhatsAppNotificationLog::query()->withoutGlobalScope('company')->create([
            'company_id' => $tokoMaju->getKey(),
            'recipient_phone' => '628123456789',
            'event_type' => WhatsAppEventType::OrderPaid,
            'message_body' => 'Struk Toko Maju gagal sebelumnya',
            'status' => WhatsAppLogStatus::Failed,
            'error_message' => 'Timeout',
        ]);

        $otherLog = WhatsAppNotificationLog::query()->withoutGlobalScope('company')->create([
            'company_id' => $otherTenant->getKey(),
            'recipient_phone' => '628999999999',
            'event_type' => WhatsAppEventType::ManualTest,
            'message_body' => 'Log rahasia Rusunawa Sejahtera',
            'status' => WhatsAppLogStatus::Sent,
        ]);

        $this->actingAs($owner1);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        Livewire::test(ListWhatsAppLogs::class)
            ->assertCanSeeTableRecords([$tokoFailedLog])
            ->assertCanNotSeeTableRecords([$otherLog])
            ->callAction(TestAction::make('resend')->table($tokoFailedLog))
            ->assertHasNoActionErrors();

        $this->assertSame(WhatsAppLogStatus::Sent, $tokoFailedLog->refresh()->status);
        $this->assertNotNull($tokoFailedLog->sent_at);
    }

    /**
     * Ensure CompanySettingsPage header action tests the saved Fonnte token and logs manual_test.
     */
    public function test_company_settings_page_runs_manual_fonnte_connection_test(): void
    {
        $this->seed(DatabaseSeeder::class);

        Http::fake([
            'https://api.fonnte.com/send' => Http::response([
                'status' => true,
                'detail' => 'test message sent',
            ], 200),
        ]);

        $owner1 = User::query()->where('email', 'owner@test.com')->firstOrFail();
        $tokoMaju = Company::query()->where('slug', 'toko-maju')->firstOrFail();

        $tokoSettings = CompanySetting::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->firstOrFail();

        $tokoSettings->update(['fonnte_token' => 'fonnte-manual-test-token']);

        $this->actingAs($owner1);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($tokoMaju, isQuiet: true);

        Livewire::test(CompanySettingsPage::class)
            ->callAction('testFonnteConnection', data: [
                'recipient_phone' => '0812-8888-9999',
                'test_message' => 'Halo test koneksi Fonnte',
            ])
            ->assertHasNoActionErrors();

        $log = WhatsAppNotificationLog::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $tokoMaju->getKey())
            ->where('event_type', WhatsAppEventType::ManualTest->value)
            ->firstOrFail();

        $this->assertSame(WhatsAppLogStatus::Sent, $log->status);
        $this->assertSame('6281288889999', $log->recipient_phone);
        $this->assertSame('Halo test koneksi Fonnte', $log->message_body);
    }
}

