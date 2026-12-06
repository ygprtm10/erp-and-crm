<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Unit;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Enums\GatewayOwner;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Enums\PaymentGatewayMode;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Events\CompanyRegistered;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\CompanySetting;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasPaymentLog;
use Modules\Platform\Models\SaasSubscription;
use Tests\TestCase;

/**
 * Unit tests verifying Platform models, encrypted settings, manual payment methods, and CompanyRegistered defaults.
 */
class PlatformModelsAndEventsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Ensure CompanyRegistered provisions default manual_only settings idempotently without any escrow wallet.
     */
    public function test_company_registered_listener_provisions_default_manual_only_settings_idempotently(): void
    {
        /** Arrange a newly created company. */
        $company = Company::factory()->create();

        /** Act by dispatching CompanyRegistered twice to verify idempotency. */
        CompanyRegistered::dispatch($company);
        CompanyRegistered::dispatch($company);

        /** Assert exactly one settings row exists with manual_only defaults. */
        $this->assertSame(1, CompanySetting::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->count());
        $settings = CompanySetting::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->firstOrFail();

        $this->assertSame(PaymentGatewayMode::ManualOnly, $settings->payment_gateway_mode);
        $this->assertFalse($settings->midtrans_is_production);
        $this->assertSame(CompanySetting::DEFAULT_TENANT_CHANNELS, $settings->resolvedEnabledCoreChannels());
        $this->assertSame('IDR', $settings->currency);
    }

    /**
     * Ensure CompanyBankAccount supports both bank_transfer and qris_static receiving methods.
     */
    public function test_company_bank_account_persists_bank_transfer_and_qris_static_methods(): void
    {
        $company = Company::factory()->create();

        $bank = CompanyBankAccount::query()->create([
            'company_id' => $company->getKey(),
            'type' => ManualPaymentMethodType::BankTransfer,
            'label' => 'BCA Operasional',
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder' => 'Toko Maju',
            'is_active' => true,
            'is_primary' => true,
        ]);

        $qris = CompanyBankAccount::query()->create([
            'company_id' => $company->getKey(),
            'type' => ManualPaymentMethodType::QrisStatic,
            'label' => 'QRIS Kasir Utama',
            'account_holder' => 'Toko Maju',
            'qris_image_path' => 'tenant-qris/qris.png',
            'qris_nmid' => 'ID102000123456',
            'is_active' => true,
            'is_primary' => false,
        ]);

        $this->assertSame(ManualPaymentMethodType::BankTransfer, $bank->type);
        $this->assertTrue($bank->is_active);
        $this->assertTrue($bank->is_primary);
        $this->assertSame(ManualPaymentMethodType::QrisStatic, $qris->type);
        $this->assertSame('ID102000123456', $qris->qris_nmid);
    }

    /**
     * Ensure CompanySetting encrypts sensitive Midtrans server keys and Fonnte tokens at rest.
     */
    public function test_company_settings_encrypts_sensitive_api_keys_at_rest(): void
    {
        /** Arrange a company with encrypted API credentials. */
        $company = Company::factory()->create();

        $settings = CompanySetting::query()->create([
            'company_id' => $company->getKey(),
            'midtrans_server_key' => 'secret-midtrans-server-key',
            'fonnte_token' => 'secret-fonnte-token',
        ]);

        /** Inspect raw database row to confirm plaintext is never persisted. */
        $rawRow = DB::table('company_settings')->where('id', $settings->getKey())->first();

        $this->assertNotSame('secret-midtrans-server-key', $rawRow->midtrans_server_key);
        $this->assertNotSame('secret-fonnte-token', $rawRow->fonnte_token);
        $this->assertSame('secret-midtrans-server-key', $settings->refresh()->midtrans_server_key);
        $this->assertSame('secret-fonnte-token', $settings->fonnte_token);
    }

    /**
     * Ensure Company::hasActiveModule enforces status and expiration boundaries accurately.
     */
    public function test_company_has_active_module_checks_status_and_expiration(): void
    {
        /** Arrange active, non-expired trial, expired trial, and expired status modules. */
        $company = Company::factory()->create();

        $activeForever = SaasModule::query()->create(['slug' => 'core-ext', 'name' => 'Core Ext', 'monthly_price' => '0.0000']);
        $trialValid = SaasModule::query()->create(['slug' => 'pos', 'name' => 'POS', 'monthly_price' => '99000.0000']);
        $trialExpired = SaasModule::query()->create(['slug' => 'laundry', 'name' => 'Laundry', 'monthly_price' => '99000.0000']);
        $statusExpired = SaasModule::query()->create(['slug' => 'hris', 'name' => 'HRIS', 'monthly_price' => '149000.0000']);

        CompanyModule::query()->create([
            'company_id' => $company->getKey(),
            'module_id' => $activeForever->getKey(),
            'status' => CompanyModuleStatus::Active,
            'expires_at' => null,
        ]);
        CompanyModule::query()->create([
            'company_id' => $company->getKey(),
            'module_id' => $trialValid->getKey(),
            'status' => CompanyModuleStatus::Trial,
            'expires_at' => now()->addDays(7),
        ]);
        CompanyModule::query()->create([
            'company_id' => $company->getKey(),
            'module_id' => $trialExpired->getKey(),
            'status' => CompanyModuleStatus::Trial,
            'expires_at' => now()->subMinute(),
        ]);
        CompanyModule::query()->create([
            'company_id' => $company->getKey(),
            'module_id' => $statusExpired->getKey(),
            'status' => CompanyModuleStatus::Expired,
            'expires_at' => now()->addDays(10),
        ]);

        /** Assert exact module activation checks. */
        $this->assertTrue($company->hasActiveModule('core-ext'));
        $this->assertTrue($company->hasActiveModule('pos'));
        $this->assertFalse($company->hasActiveModule('laundry'));
        $this->assertFalse($company->hasActiveModule('hris'));
        $this->assertFalse($company->hasActiveModule('nonexistent'));
    }

    /**
     * Ensure subscription and payment log models persist decimal and enum casts accurately.
     */
    public function test_subscription_and_payment_log_models_persist_correctly(): void
    {
        /** Arrange subscription and payment log records. */
        $company = Company::factory()->create();

        $subscription = SaasSubscription::query()->create([
            'company_id' => $company->getKey(),
            'order_number' => 'SUB-20261127-001',
            'module_ids' => [1, 2],
            'amount' => '199000.0000',
            'status' => SubscriptionStatus::Paid,
            'paid_at' => now(),
        ]);

        $log = SaasPaymentLog::query()->create([
            'saas_subscription_id' => $subscription->getKey(),
            'gateway_owner' => GatewayOwner::Platform,
            'event' => 'settlement',
            'http_status' => 200,
            'payload' => ['transaction_status' => 'settlement'],
        ]);

        /** Assert exact model types, casts, and relationships. */
        $this->assertSame(SubscriptionStatus::Paid, $subscription->status);
        $this->assertSame('199000.0000', $subscription->amount);
        $this->assertTrue($log->subscription->is($subscription));
        $this->assertSame(GatewayOwner::Platform, $log->gateway_owner);
    }
}
