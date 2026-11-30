<?php

declare(strict_types=1);

namespace Modules\Platform\Tests\Unit;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Exceptions\InvalidMidtransSignatureException;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Models\SaasPaymentLog;
use Modules\Platform\Models\SaasSubscription;
use Modules\Platform\Services\SaasMidtransWebhookService;
use Tests\TestCase;

/**
 * Unit tests verifying SaaS Midtrans webhook signature checks, expiry accumulation, and idempotency.
 */
class SaasMidtransWebhookServiceTest extends TestCase
{
    use RefreshDatabase;

    private const SERVER_KEY = 'SB-Mid-server-platform-webhook';

    private SaasMidtransWebhookService $webhookService;

    /**
     * Configure Platform Midtrans credentials and resolve webhook service before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.midtrans.is_production' => false,
            'services.midtrans.server_key' => self::SERVER_KEY,
            'services.midtrans.client_key' => 'SB-Mid-client-platform-webhook',
        ]);

        $this->webhookService = app(SaasMidtransWebhookService::class);
    }

    /**
     * Ensure settlement webhook activates new modules, accumulates active expires_at, and preserves longer dependencies.
     */
    public function test_settlement_webhook_activates_and_accumulates_expiry_idempotently(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-28 10:00:00'));

        try {
            $pos = SaasModule::query()->create(['slug' => 'pos', 'name' => 'POS', 'monthly_price' => '99000.0000']);
            $qr = SaasModule::query()->create([
                'slug' => 'qr_order',
                'name' => 'QR Order',
                'monthly_price' => '59000.0000',
                'required_modules' => ['pos'],
            ]);
            $accounting = SaasModule::query()->create(['slug' => 'accounting', 'name' => 'Accounting', 'monthly_price' => '149000.0000']);

            $company = Company::factory()->create();
            $activate = app(ActivateCompanyModulesAction::class);

            /** POS is active for 12 months (longer than QR Order's 2-month renewal), Accounting expires in 1 month. */
            $posLongExpiry = now()->addMonthsNoOverflow(12);
            $accountingExistingExpiry = now()->addMonth();
            $activate->execute($company, [$pos->getKey()], expiresAt: $posLongExpiry, status: CompanyModuleStatus::Active);
            $activate->execute($company, [$accounting->getKey()], expiresAt: $accountingExistingExpiry, status: CompanyModuleStatus::Active);

            $subscription = SaasSubscription::query()->withoutGlobalScope('company')->create([
                'company_id' => $company->getKey(),
                'bundle_id' => null,
                'order_number' => 'SUB-20261128-ACC001',
                'module_ids' => [$qr->getKey(), $accounting->getKey()],
                'amount' => '416000.0000',
                'duration_months' => 2,
                'status' => SubscriptionStatus::Pending,
            ]);

            $payload = $this->signedPayload('SUB-20261128-ACC001', '200', '416000.00', 'settlement');

            /** Act 1: process settlement webhook. */
            $settled = $this->webhookService->handle($payload);

            $this->assertSame(SubscriptionStatus::Paid, $settled->status);
            $this->assertNotNull($settled->paid_at);

            $qrEntitlement = CompanyModule::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->where('module_id', $qr->getKey())->firstOrFail();
            $accEntitlement = CompanyModule::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->where('module_id', $accounting->getKey())->firstOrFail();
            $posEntitlement = CompanyModule::query()->withoutGlobalScope('company')->where('company_id', $company->getKey())->where('module_id', $pos->getKey())->firstOrFail();

            /** New QR Order starts from now() + 2 months; Accounting accumulates +2 months on existing 1 month; POS stays 12 months. */
            $this->assertSame('2027-01-28 10:00:00', $qrEntitlement->expires_at?->format('Y-m-d H:i:s'));
            $this->assertSame('2027-02-28 10:00:00', $accEntitlement->expires_at?->format('Y-m-d H:i:s'));
            $this->assertSame($posLongExpiry->format('Y-m-d H:i:s'), $posEntitlement->expires_at?->format('Y-m-d H:i:s'));

            /** Act 2: replay identical settlement webhook and verify expires_at does NOT extend twice. */
            $replayed = $this->webhookService->handle($payload);
            $this->assertSame(SubscriptionStatus::Paid, $replayed->status);
            $this->assertSame('2027-02-28 10:00:00', $accEntitlement->refresh()->expires_at?->format('Y-m-d H:i:s'));
            $this->assertSame(2, SaasPaymentLog::query()->where('saas_subscription_id', $subscription->getKey())->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Ensure expire/cancel webhooks update status without activating modules, and invalid signatures/amounts fail.
     */
    public function test_rejects_invalid_signature_and_handles_expire_or_failed_statuses(): void
    {
        $pos = SaasModule::query()->create(['slug' => 'pos', 'name' => 'POS', 'monthly_price' => '99000.0000']);
        $company = Company::factory()->create();

        $expiringSub = SaasSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'order_number' => 'SUB-20261128-EXP001',
            'module_ids' => [$pos->getKey()],
            'amount' => '99000.0000',
            'duration_months' => 1,
            'status' => SubscriptionStatus::Pending,
        ]);

        /** Invalid signature raises InvalidMidtransSignatureException. */
        try {
            $this->webhookService->handle([
                'order_id' => 'SUB-20261128-EXP001',
                'status_code' => '200',
                'gross_amount' => '99000.00',
                'transaction_status' => 'settlement',
                'signature_key' => 'forged-signature',
            ]);
            $this->fail('Expected InvalidMidtransSignatureException for forged signature.');
        } catch (InvalidMidtransSignatureException $exception) {
            $this->assertStringContainsString('Invalid Platform Midtrans webhook signature', $exception->getMessage());
        }

        /** Mismatched gross_amount raises InvalidArgumentException. */
        try {
            $this->webhookService->handle($this->signedPayload('SUB-20261128-EXP001', '200', '50000.00', 'settlement'));
            $this->fail('Expected InvalidArgumentException for mismatched gross_amount.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('does not match', $exception->getMessage());
        }

        /** Expire status transitions subscription to Expired without activating the module. */
        $expired = $this->webhookService->handle($this->signedPayload('SUB-20261128-EXP001', '202', '99000.00', 'expire'));
        $this->assertSame(SubscriptionStatus::Expired, $expired->status);
        $this->assertFalse($company->hasActiveModule('pos'));

        /** Deny status transitions subscription to Failed. */
        $failingSub = SaasSubscription::query()->withoutGlobalScope('company')->create([
            'company_id' => $company->getKey(),
            'order_number' => 'SUB-20261128-FAIL01',
            'module_ids' => [$pos->getKey()],
            'amount' => '99000.0000',
            'duration_months' => 1,
            'status' => SubscriptionStatus::Pending,
        ]);

        $failed = $this->webhookService->handle($this->signedPayload($failingSub->order_number, '202', '99000.00', 'deny'));
        $this->assertSame(SubscriptionStatus::Failed, $failed->status);
    }

    /**
     * Build a signed Midtrans webhook payload matching Platform Server Key SHA-512 rules.
     *
     * @return array<string, mixed>
     */
    private function signedPayload(string $orderId, string $statusCode, string $grossAmount, string $transactionStatus): array
    {
        return [
            'order_id' => $orderId,
            'status_code' => $statusCode,
            'gross_amount' => $grossAmount,
            'transaction_status' => $transactionStatus,
            'payment_type' => 'qris',
            'signature_key' => hash('sha512', $orderId.$statusCode.$grossAmount.self::SERVER_KEY),
        ];
    }
}

