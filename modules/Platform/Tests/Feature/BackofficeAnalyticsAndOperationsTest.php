<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Platform\Database\Seeders\DemoSubscriptionHistorySeeder;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransDisplayMode;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Enums\PromoApplicableTarget;
use Modules\Platform\Enums\PromoDiscountType;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Filament\Admin\Resources\PlatformAuditLogResource;
use Modules\Platform\Filament\Admin\Resources\PlatformUserResource;
use Modules\Platform\Filament\Admin\Resources\PlatformUserResource\Pages\ListPlatformUsers;
use Modules\Platform\Filament\Admin\Resources\PlatformWebhookLogResource;
use Modules\Platform\Filament\Admin\Resources\SaasBundleResource\Pages\EditSaasBundle;
use Modules\Platform\Filament\Admin\Resources\SaasPromoCodeResource;
use Modules\Platform\Filament\Admin\Resources\SaasPromoCodeResource\Pages\CreateSaasPromoCode;
use Modules\Platform\Filament\Admin\Resources\SubscriptionInvoiceResource;
use Modules\Platform\Models\PlatformAuditLog;
use Modules\Platform\Models\PlatformWebhookLog;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasSubscription;
use Modules\Platform\Services\PlatformPaymentSettingService;
use Tests\TestCase;

/**
 * Verifies /backoffice SaaS revenue analytics dashboard, user & invoice resources, Excel/PDF exports, audit logs, sanitized webhook logs, and strict Super Admin RBAC.
 */
class BackofficeAnalyticsAndOperationsTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_SERVER_KEY = 'SB-Mid-server-backoffice-audit-secret';

    /**
     * Configure Platform Midtrans credentials for webhook signature testing.
     */
    protected function setUp(): void
    {
        parent::setUp();

        app(PlatformPaymentSettingService::class)->updateSettings([
            'is_enabled' => true,
            'environment' => 'sandbox',
            'merchant_id' => 'PLAT-BACKOFFICE-01',
            'client_key' => 'SB-Mid-client-backoffice-audit-public',
            'server_key' => self::PLATFORM_SERVER_KEY,
            'payment_display_mode' => MidtransDisplayMode::Both->value,
            'default_payment_mode' => MidtransPaymentMode::Snap->value,
            'enabled_core_channels' => MidtransCoreChannel::values(),
        ]);
    }

    /**
     * Ensure Super Admin accesses Dashboard KPIs/charts and every new /backoffice operational resource with HTTP 200 OK.
     */
    public function test_super_admin_can_access_dashboard_analytics_and_all_backoffice_resources(): void
    {
        $this->seed([DatabaseSeeder::class, DemoSubscriptionHistorySeeder::class]);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();

        /** Dashboard renders revenue KPI cards, 6-month revenue chart, plan distribution chart, and recent invoices. */
        $this->actingAs($superAdmin)
            ->get('/backoffice')
            ->assertOk()
            ->assertSee('Pendapatan Bulan Ini')
            ->assertSee('Total Pendapatan Keseluruhan')
            ->assertSee('Perusahaan Aktif')
            ->assertSee('Total Pengguna Terdaftar')
            ->assertSee('Pendapatan Langganan 6 Bulan Terakhir')
            ->assertSee('Sebaran Paket Tenant Saat Ini')
            ->assertSee('Transaksi Langganan Terbaru');

        $urls = [
            PlatformUserResource::getUrl('index', panel: 'admin'),
            SubscriptionInvoiceResource::getUrl('index', panel: 'admin'),
            SaasPromoCodeResource::getUrl('index', panel: 'admin'),
            PlatformWebhookLogResource::getUrl('index', panel: 'admin'),
            PlatformAuditLogResource::getUrl('index', panel: 'admin'),
        ];

        foreach ($urls as $url) {
            $this->actingAs($superAdmin)
                ->get($url)
                ->assertOk();
        }
    }

    /**
     * Ensure Excel (.xlsx) revenue export returns valid OpenSpout spreadsheet headers and SUB-... receipt PDF starts with %PDF-.
     */
    public function test_super_admin_can_export_revenue_excel_and_download_subscription_receipt_pdf(): void
    {
        $this->seed([DatabaseSeeder::class, DemoSubscriptionHistorySeeder::class]);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $paidInvoice = SaasSubscription::query()
            ->withoutGlobalScope('company')
            ->where('status', SubscriptionStatus::Paid->value)
            ->firstOrFail();

        /** 1. Export Laporan Pendapatan (.xlsx). */
        $excelResponse = $this->actingAs($superAdmin)
            ->get(route('platform.backoffice.subscriptions.export-excel', ['status' => 'paid']));

        $excelResponse->assertOk();
        $excelResponse->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $excelBinary = $excelResponse->streamedContent();
        $this->assertStringStartsWith('PK', $excelBinary);

        /** 2. Unduh Kwitansi PDF (SUB-...). */
        $pdfResponse = $this->actingAs($superAdmin)
            ->get(route('platform.backoffice.subscriptions.receipt-pdf', ['subscriptionId' => $paidInvoice->getKey()]));

        $pdfResponse->assertOk();
        $pdfResponse->assertHeader('content-type', 'application/pdf');
        $pdfBinary = $pdfResponse->streamedContent();
        $this->assertStringStartsWith('%PDF-', $pdfBinary);
    }

    /**
     * Ensure Super Admin edits (bundle update, promo code creation, manual user email verification) are persisted to platform_audit_logs.
     */
    public function test_super_admin_actions_are_recorded_in_platform_audit_logs(): void
    {
        $this->seed(DatabaseSeeder::class);

        $superAdmin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $proBundle = SaasBundle::query()->where('slug', 'pro')->firstOrFail();
        $unverifiedUser = User::factory()->unverified()->create([
            'name' => 'Calon Owner Baru',
            'email' => 'unverified.owner@test.com',
        ]);

        $this->actingAs($superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        /** 1. Edit SaasBundle -> records bundle.updated. */
        Livewire::test(EditSaasBundle::class, ['record' => $proBundle->getKey()])
            ->fillForm([
                'monthly_price' => '210000.0000',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        /** 2. Create SaasPromoCode -> records promo_code.created. */
        Livewire::test(CreateSaasPromoCode::class)
            ->fillForm([
                'code' => 'BARU2026',
                'name' => 'Promo Tahun Baru',
                'discount_type' => PromoDiscountType::Fixed->value,
                'discount_value' => '25000.0000',
                'min_transaction_amount' => '100000.0000',
                'applicable_target' => PromoApplicableTarget::All->value,
                'max_uses_per_company' => 1,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        /** 3. Manual email verification on PlatformUserResource -> verifies email and records user.email_verified_manually. */
        Livewire::test(ListPlatformUsers::class)
            ->callTableAction('verifyEmailManually', $unverifiedUser);

        $this->assertNotNull($unverifiedUser->refresh()->email_verified_at);

        $actions = PlatformAuditLog::query()->pluck('action')->all();
        $this->assertContains('bundle.updated', $actions);
        $this->assertContains('promo_code.created', $actions);
        $this->assertContains('user.email_verified_manually', $actions);
    }

    /**
     * Ensure incoming Platform Midtrans webhooks record rows in platform_webhook_logs while never storing server_key.
     */
    public function test_platform_midtrans_webhook_records_sanitized_logs_without_server_key(): void
    {
        $this->seed(DatabaseSeeder::class);

        $company = Company::query()->where('slug', 'rusunawa-sejahtera')->firstOrFail();
        $proBundle = SaasBundle::query()->where('slug', 'pro')->firstOrFail();

        $pending = SaasSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'bundle_id' => $proBundle->getKey(),
            'order_number' => 'SUB-20261207-WHLOG1',
            'module_ids' => $proBundle->module_ids,
            'amount' => '199000.0000',
            'base_amount' => '199000.0000',
            'duration_months' => 1,
            'billing_cycle' => 'monthly',
            'status' => SubscriptionStatus::Pending,
        ]);

        /** 1. Valid settlement webhook with sneaky server_key field injected in body -> processed & stripped. */
        $signature = hash('sha512', $pending->order_number.'200'.'199000.00'.self::PLATFORM_SERVER_KEY);

        $this->postJson('/api/v1/platform/webhooks/midtrans', [
            'order_id' => $pending->order_number,
            'status_code' => '200',
            'gross_amount' => '199000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $signature,
            'server_key' => self::PLATFORM_SERVER_KEY,
        ])->assertOk();

        $processedLog = PlatformWebhookLog::query()
            ->where('order_id', $pending->order_number)
            ->firstOrFail();

        $this->assertTrue($processedLog->signature_valid);
        $this->assertSame('processed', $processedLog->processed_status);
        $this->assertSame(200, $processedLog->http_status);
        $this->assertArrayNotHasKey('server_key', $processedLog->payload ?? []);
        $this->assertStringNotContainsString(self::PLATFORM_SERVER_KEY, json_encode($processedLog->payload));

        /** 2. Invalid signature webhook -> 403 and logged as failed with signature_valid = false. */
        $this->postJson('/api/v1/platform/webhooks/midtrans', [
            'order_id' => 'SUB-20261207-BADSIG',
            'status_code' => '200',
            'gross_amount' => '199000.00',
            'transaction_status' => 'settlement',
            'signature_key' => 'forged-signature',
            'server_key' => self::PLATFORM_SERVER_KEY,
        ])->assertForbidden();

        $failedLog = PlatformWebhookLog::query()
            ->where('order_id', 'SUB-20261207-BADSIG')
            ->firstOrFail();

        $this->assertFalse($failedLog->signature_valid);
        $this->assertSame('failed', $failedLog->processed_status);
        $this->assertSame(403, $failedLog->http_status);
        $this->assertStringNotContainsString(self::PLATFORM_SERVER_KEY, json_encode($failedLog->payload));
    }

    /**
     * Ensure regular tenant user (rusunawa@test.com) is strictly forbidden from all Backoffice resources, Excel export, and PDF receipts.
     */
    public function test_non_super_admin_tenant_user_is_forbidden_from_backoffice_resources_exports_and_pdf(): void
    {
        $this->seed([DatabaseSeeder::class, DemoSubscriptionHistorySeeder::class]);

        $tenantUser = User::query()->where('email', 'rusunawa@test.com')->firstOrFail();
        $paidInvoice = SaasSubscription::query()
            ->withoutGlobalScope('company')
            ->where('status', SubscriptionStatus::Paid->value)
            ->firstOrFail();

        $forbiddenUrls = [
            '/backoffice',
            PlatformUserResource::getUrl('index', panel: 'admin'),
            SubscriptionInvoiceResource::getUrl('index', panel: 'admin'),
            SaasPromoCodeResource::getUrl('index', panel: 'admin'),
            PlatformWebhookLogResource::getUrl('index', panel: 'admin'),
            PlatformAuditLogResource::getUrl('index', panel: 'admin'),
            route('platform.backoffice.subscriptions.export-excel'),
            route('platform.backoffice.subscriptions.receipt-pdf', ['subscriptionId' => $paidInvoice->getKey()]),
        ];

        foreach ($forbiddenUrls as $url) {
            $this->actingAs($tenantUser)
                ->get($url)
                ->assertForbidden();
        }
    }
}
