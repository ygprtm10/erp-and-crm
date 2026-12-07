<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use App\Models\Company;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Modules\Platform\Actions\ActivateCompanyModulesAction;
use Modules\Platform\Enums\CompanyModuleStatus;
use Modules\Platform\Enums\GatewayOwner;
use Modules\Platform\Enums\SubscriptionStatus;
use Modules\Platform\Exceptions\InvalidMidtransSignatureException;
use Modules\Platform\Models\CompanyModule;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasPaymentLog;
use Modules\Platform\Models\SaasSubscription;
use Throwable;

/**
 * Verifies Platform Midtrans webhooks for SaaS subscriptions, logs raw payloads, and activates modules idempotently.
 */
class SaasMidtransWebhookService
{
    private const MONEY_SCALE = 4;

    /**
     * Inject Platform gateway resolver, module activation action, and promo code redemption service.
     */
    public function __construct(
        private readonly PaymentGatewayResolver $paymentGatewayResolver,
        private readonly ActivateCompanyModulesAction $activateCompanyModulesAction,
        private readonly SaasPromoCodeService $promoCodeService,
    ) {}

    /**
     * Validate signature, persist audit log, update subscription status, and activate/extend modules on settlement.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handle(array $payload): SaasSubscription
    {
        $orderNumber = trim((string) ($payload['order_id'] ?? ''));
        $statusCode = (string) ($payload['status_code'] ?? '');
        $rawGrossAmount = (string) ($payload['gross_amount'] ?? '');
        $signatureKey = (string) ($payload['signature_key'] ?? '');
        $transactionStatus = strtolower(trim((string) ($payload['transaction_status'] ?? '')));

        if ($orderNumber === '' || $statusCode === '' || $rawGrossAmount === '' || $signatureKey === '' || $transactionStatus === '') {
            throw new InvalidArgumentException('Incomplete Midtrans subscription webhook payload.');
        }

        if (! preg_match('/^\d+(\.\d+)?$/', trim($rawGrossAmount))) {
            throw new InvalidArgumentException('Invalid decimal format for webhook gross_amount.');
        }

        $credentials = $this->paymentGatewayResolver->resolveForPlatformSubscription();
        $expectedSignature = hash('sha512', $orderNumber.$statusCode.$rawGrossAmount.$credentials->serverKey);

        if (! hash_equals($expectedSignature, $signatureKey)) {
            throw new InvalidMidtransSignatureException('Invalid Platform Midtrans webhook signature.');
        }

        $normalizedGrossAmount = bcadd(trim($rawGrossAmount), '0', self::MONEY_SCALE);

        return $this->applyMidtransPayload(
            orderNumber: $orderNumber,
            payload: $payload,
            eventPrefix: 'midtrans_webhook_',
            expectedGrossAmount: $normalizedGrossAmount,
        );
    }

    /**
     * Actively query Platform Midtrans Status API for a pending subscription invoice and activate modules idempotently.
     */
    public function syncSubscriptionStatusFromMidtrans(SaasSubscription $subscription): SaasSubscription
    {
        $current = $subscription->fresh() ?? $subscription;

        if (in_array($current->status, [SubscriptionStatus::Paid, SubscriptionStatus::Cancelled], true)) {
            return $current;
        }

        $orderNumber = trim((string) $current->order_number);

        if ($orderNumber === '') {
            throw new DomainException('Nomor tagihan langganan SaaS tidak valid.');
        }

        $credentials = $this->paymentGatewayResolver->resolveForPlatformSubscription();
        $coreBaseUrl = $this->paymentGatewayResolver->resolveCoreBaseUrl($credentials->isProduction);

        try {
            $response = Http::withBasicAuth($credentials->serverKey, '')
                ->acceptJson()
                ->timeout(10)
                ->get("{$coreBaseUrl}/{$orderNumber}/status");
        } catch (Throwable $exception) {
            throw new DomainException('Gagal menghubungi Midtrans Platform Status API: '.$exception->getMessage(), previous: $exception);
        }

        $responseJson = $response->json();

        /** Midtrans returns 404 when the Snap invoice was generated but customer has not chosen a channel yet. */
        if ($response->status() === 404 || (is_array($responseJson) && (string) ($responseJson['status_code'] ?? '') === '404')) {
            return $current;
        }

        if (in_array($response->status(), [401, 403], true)) {
            throw new DomainException("Autentikasi Server Key Midtrans Platform ditolak (HTTP {$response->status()}).");
        }

        if ($response->failed() || ! is_array($responseJson) || ! filled($responseJson['transaction_status'] ?? null)) {
            throw new DomainException("Midtrans Status API mengembalikan respon tidak valid (HTTP {$response->status()}).");
        }

        return $this->applyMidtransPayload(
            orderNumber: $orderNumber,
            payload: $responseJson,
            eventPrefix: 'midtrans_sync_',
            expectedGrossAmount: null,
        );
    }

    /**
     * Lock subscription, record payment audit log, and activate/extend modules idempotently.
     *
     * @param  array<string, mixed>  $payload
     */
    private function applyMidtransPayload(
        string $orderNumber,
        array $payload,
        string $eventPrefix,
        ?string $expectedGrossAmount = null,
    ): SaasSubscription {
        $transactionStatus = strtolower(trim((string) ($payload['transaction_status'] ?? '')));
        $targetStatus = $this->mapTransactionStatus(
            $transactionStatus,
            isset($payload['fraud_status']) ? (string) $payload['fraud_status'] : null,
        );

        return DB::transaction(function () use ($orderNumber, $transactionStatus, $targetStatus, $payload, $eventPrefix, $expectedGrossAmount): SaasSubscription {
            /** @var SaasSubscription|null $subscription */
            $subscription = SaasSubscription::query()
                ->withoutGlobalScope('company')
                ->where('order_number', $orderNumber)
                ->lockForUpdate()
                ->first();

            if (! $subscription instanceof SaasSubscription) {
                throw new DomainException("SaaS subscription [{$orderNumber}] not found.");
            }

            if ($expectedGrossAmount !== null) {
                $expectedAmount = bcadd((string) $subscription->amount, '0', self::MONEY_SCALE);
                if (bccomp($expectedGrossAmount, $expectedAmount, self::MONEY_SCALE) !== 0) {
                    throw new InvalidArgumentException('Webhook gross_amount does not match subscription amount.');
                }
            }

            /** Always persist raw Midtrans payload to saas_payment_logs before processing state transitions. */
            SaasPaymentLog::query()->create([
                'saas_subscription_id' => $subscription->getKey(),
                'trx_order_id' => null,
                'gateway_owner' => GatewayOwner::Platform,
                'event' => $eventPrefix.$transactionStatus,
                'http_status' => 200,
                'payload' => $payload,
            ]);

            /** Enforce idempotency: never re-activate or re-extend once subscription is already paid. */
            if ($subscription->status === SubscriptionStatus::Paid) {
                return $subscription;
            }

            if ($targetStatus === SubscriptionStatus::Paid) {
                $subscription->update([
                    'status' => SubscriptionStatus::Paid,
                    'paid_at' => now(),
                ]);

                $this->activateOrExtendModules($subscription);

                return $subscription->refresh();
            }

            if (in_array($targetStatus, [SubscriptionStatus::Expired, SubscriptionStatus::Failed, SubscriptionStatus::Cancelled], true)) {
                $updates = [
                    'status' => $targetStatus,
                ];

                if ($targetStatus === SubscriptionStatus::Cancelled && $subscription->cancelled_at === null) {
                    $updates['cancelled_at'] = now();
                }

                $subscription->update($updates);

                /** Release any reserved promo code quota so the company or other tenants can reuse it. */
                $this->promoCodeService->releaseRedemption($subscription);
            }

            return $subscription->refresh();
        });
    }

    /**
     * Activate or accumulate expires_at for all modules covered by a settled SaaS subscription.
     */
    private function activateOrExtendModules(SaasSubscription $subscription): void
    {
        $company = Company::query()->findOrFail($subscription->company_id);
        $moduleIds = $this->resolveSubscriptionModuleIds($subscription);
        $durationMonths = max(1, (int) $subscription->duration_months);

        foreach ($moduleIds as $moduleId) {
            $targetExpiry = $this->calculateAccumulatedExpiry($company, $moduleId, $durationMonths);

            $this->activateCompanyModulesAction->execute(
                company: $company,
                moduleIds: [$moduleId],
                expiresAt: $targetExpiry,
                status: CompanyModuleStatus::Active,
                preserveLongerDependencyExpiry: true,
            );
        }

        /** Clear company trial end timestamp once paid modules replace active trial entitlements. */
        if ($company->trial_ends_at !== null && $company->hasActivePaidModule() && ! $company->isOnActiveTrial()) {
            $company->update([
                'trial_ends_at' => null,
            ]);
        }
    }

    /**
     * Resolve module IDs stored on the subscription or fallback to its linked bundle.
     *
     * @return array<int, int>
     */
    private function resolveSubscriptionModuleIds(SaasSubscription $subscription): array
    {
        $ids = is_array($subscription->module_ids) ? $subscription->module_ids : [];
        $bundle = null;

        if ($ids === [] && $subscription->bundle_id !== null) {
            $bundle = SaasBundle::query()->find($subscription->bundle_id);
            $ids = is_array($bundle?->module_ids) ? $bundle->module_ids : [];
        }

        $normalized = array_values(array_unique(array_map(
            static fn (mixed $id): int => (int) $id,
            array_filter($ids, static fn (mixed $id): bool => is_numeric($id) && (int) $id > 0),
        )));

        if ($normalized === []) {
            if ($bundle instanceof SaasBundle && $bundle->slug === 'starter') {
                return [];
            }

            throw new DomainException("Subscription [{$subscription->order_number}] has no target modules.");
        }

        return $normalized;
    }

    /**
     * Accumulate duration from existing future expires_at when active, or from now() when new/trial/expired.
     */
    private function calculateAccumulatedExpiry(Company $company, int $moduleId, int $durationMonths): ?CarbonInterface
    {
        $existing = CompanyModule::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $company->getKey())
            ->where('module_id', $moduleId)
            ->first();

        if (
            $existing instanceof CompanyModule
            && $existing->is_active
            && ! $existing->is_trial
            && $existing->status === CompanyModuleStatus::Active
        ) {
            if ($existing->expires_at === null) {
                return null;
            }

            if ($existing->expires_at->isFuture()) {
                return $existing->expires_at->copy()->addMonthsNoOverflow($durationMonths);
            }
        }

        return now()->addMonthsNoOverflow($durationMonths);
    }

    /**
     * Map Midtrans transaction_status and fraud_status to internal SubscriptionStatus enum.
     */
    private function mapTransactionStatus(string $transactionStatus, ?string $fraudStatus): SubscriptionStatus
    {
        if ($transactionStatus === 'settlement') {
            return SubscriptionStatus::Paid;
        }

        if ($transactionStatus === 'capture') {
            $normalizedFraud = strtolower(trim((string) ($fraudStatus ?? 'accept')));

            return $normalizedFraud === 'accept'
                ? SubscriptionStatus::Paid
                : SubscriptionStatus::Pending;
        }

        if ($transactionStatus === 'expire') {
            return SubscriptionStatus::Expired;
        }

        if ($transactionStatus === 'cancel') {
            return SubscriptionStatus::Cancelled;
        }

        if (in_array($transactionStatus, ['deny', 'failure'], true)) {
            return SubscriptionStatus::Failed;
        }

        return SubscriptionStatus::Pending;
    }
}

