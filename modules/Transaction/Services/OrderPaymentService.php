<?php

declare(strict_types=1);

namespace Modules\Transaction\Services;

use App\Models\Company;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Modules\Accounting\Models\Account;
use Modules\Core\Models\Voucher;
use Modules\Platform\Enums\GatewayOwner;
use Modules\Platform\Enums\ManualPaymentMethodType;
use Modules\Platform\Models\CompanyBankAccount;
use Modules\Platform\Services\PaymentGatewayResolver;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentGatewayMode;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Events\OrderPaid;
use Modules\Transaction\Exceptions\InvalidMidtransSignatureException;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderLog;
use Modules\Transaction\Models\OrderVoucher;
use Modules\Transaction\Models\Payment;
use Throwable;

/**
 * Handles manual payments, customer payment proof submission/verification, BYOG Midtrans webhooks, and OrderPaid dispatch.
 */
class OrderPaymentService
{
    private const MONEY_SCALE = 4;

    /**
     * Inject the Platform PaymentGatewayResolver for tenant BYOG Midtrans signature verification.
     */
    public function __construct(
        private readonly PaymentGatewayResolver $paymentGatewayResolver,
    ) {}

    /**
     * Record an immediately settled manual cash, transfer, QRIS, or quota payment and transition order status when fully paid.
     */
    public function recordManualPayment(
        Order $order,
        PaymentMethod $method,
        string $amount,
        ?Account $account = null,
        ?User $recordedBy = null,
        ?CarbonInterface $paidAt = null,
        ?string $gatewayReference = null,
        ?string $notes = null,
    ): Payment {
        $normalizedAmount = $this->normalizePositiveMoney($amount, 'amount');

        $dispatchOrderPaid = false;

        /** @var Payment $payment */
        $payment = DB::transaction(function () use (
            $order,
            $method,
            $normalizedAmount,
            $account,
            $recordedBy,
            $paidAt,
            $gatewayReference,
            $notes,
            &$dispatchOrderPaid,
        ): Payment {
            $lockedOrder = Order::query()
                ->withoutGlobalScope('company')
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedOrder instanceof Order) {
                throw new DomainException('Order not found.');
            }

            if ($lockedOrder->order_status === OrderStatus::Cancelled) {
                throw new DomainException('Cannot record payment for a cancelled order.');
            }

            if (in_array($lockedOrder->payment_status, [PaymentStatus::Paid, PaymentStatus::Refunded], true)) {
                throw new DomainException('Order has already been settled or refunded.');
            }

            if ($account instanceof Account && (int) $account->company_id !== (int) $lockedOrder->company_id) {
                throw new InvalidArgumentException('Payment account does not belong to the order company.');
            }

            $existingPaid = $this->sumPaidPayments((int) $lockedOrder->getKey());
            $newTotalPaid = bcadd($existingPaid, $normalizedAmount, self::MONEY_SCALE);
            $returnedCredit = bcadd((string) ($lockedOrder->returned_credit_amount ?? '0.0000'), '0', self::MONEY_SCALE);
            $payableTotal = bcsub(bcadd((string) $lockedOrder->grand_total, '0', self::MONEY_SCALE), $returnedCredit, self::MONEY_SCALE);
            if (bccomp($payableTotal, '0.0000', self::MONEY_SCALE) < 0) {
                $payableTotal = '0.0000';
            }

            if (bccomp($newTotalPaid, $payableTotal, self::MONEY_SCALE) > 0) {
                throw new DomainException('Payment amount exceeds the remaining unpaid order balance.');
            }

            $payment = Payment::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $lockedOrder->company_id,
                    'order_id' => $lockedOrder->getKey(),
                    'account_id' => $account?->getKey(),
                    'payment_method' => $method,
                    'gateway_mode' => PaymentGatewayMode::Manual,
                    'amount' => $normalizedAmount,
                    'gateway_fee_amount' => '0.0000',
                    'platform_fee_amount' => '0.0000',
                    'net_amount' => $normalizedAmount,
                    'paid_at' => $paidAt ?? now(),
                    'gateway_reference' => $gatewayReference,
                    'status' => PaymentTransactionStatus::Paid,
                ]);

            $isFullyPaid = bccomp($newTotalPaid, $payableTotal, self::MONEY_SCALE) >= 0;

            $lockedOrder->update([
                'payment_status' => $isFullyPaid ? PaymentStatus::Paid : PaymentStatus::Partial,
            ]);

            OrderLog::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $lockedOrder->company_id,
                    'order_id' => $lockedOrder->getKey(),
                    'event' => 'manual_payment_recorded',
                    'payload' => [
                        'payment_id' => $payment->getKey(),
                        'payment_method' => $method->value,
                        'amount' => $normalizedAmount,
                        'total_paid' => $newTotalPaid,
                        'payment_status' => $isFullyPaid ? PaymentStatus::Paid->value : PaymentStatus::Partial->value,
                        'notes' => $notes,
                    ],
                    'created_by' => $recordedBy?->getKey(),
                ]);

            $dispatchOrderPaid = $isFullyPaid;

            return $payment;
        });

        if ($dispatchOrderPaid) {
            $freshOrder = $order->fresh(['items.variant.product', 'payments', 'branch', 'company']);

            if ($freshOrder instanceof Order) {
                OrderPaid::dispatch($freshOrder, $payment);
            }
        }

        return $payment;
    }

    /**
     * Submit customer manual transfer/static QRIS payment proof into waiting_verification without settling the order.
     */
    public function submitManualPaymentProof(
        Order $order,
        int $manualPaymentMethodId,
        string $amount,
        string $proofImagePath,
        ?string $senderName = null,
        ?string $senderNote = null,
    ): Payment {
        $normalizedAmount = $this->normalizePositiveMoney($amount, 'amount');
        $cleanProofPath = trim($proofImagePath);

        if ($cleanProofPath === '') {
            throw new InvalidArgumentException('Payment proof image path is required.');
        }

        /** @var Payment $payment */
        $payment = DB::transaction(function () use (
            $order,
            $manualPaymentMethodId,
            $normalizedAmount,
            $cleanProofPath,
            $senderName,
            $senderNote,
        ): Payment {
            $lockedOrder = Order::query()
                ->withoutGlobalScope('company')
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedOrder instanceof Order) {
                throw new DomainException('Order not found.');
            }

            if ($lockedOrder->order_status === OrderStatus::Cancelled) {
                throw new DomainException('Cannot submit payment proof for a cancelled order.');
            }

            if (in_array($lockedOrder->payment_status, [PaymentStatus::Paid, PaymentStatus::Refunded], true)) {
                throw new DomainException('Order has already been settled or refunded.');
            }

            $manualMethod = CompanyBankAccount::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $lockedOrder->company_id)
                ->whereKey($manualPaymentMethodId)
                ->first();

            if (! $manualMethod instanceof CompanyBankAccount) {
                throw new InvalidArgumentException('Selected manual payment method does not belong to the order company.');
            }

            if (! $manualMethod->is_active) {
                throw new DomainException('Selected manual payment method is currently inactive.');
            }

            $existingPaid = $this->sumPaidPayments((int) $lockedOrder->getKey());
            $grandTotal = bcadd((string) $lockedOrder->grand_total, '0', self::MONEY_SCALE);
            $remainingBalance = bcsub($grandTotal, $existingPaid, self::MONEY_SCALE);

            if (bccomp($normalizedAmount, $remainingBalance, self::MONEY_SCALE) > 0) {
                throw new DomainException('Payment proof amount exceeds the remaining unpaid order balance.');
            }

            $paymentMethod = $manualMethod->type === ManualPaymentMethodType::QrisStatic
                ? PaymentMethod::Qris
                : PaymentMethod::Transfer;

            $mappedAccountId = $this->resolveValidCompanyAccountId(
                companyId: (int) $lockedOrder->company_id,
                candidateAccountId: $manualMethod->accounting_account_id !== null ? (int) $manualMethod->accounting_account_id : null,
            );

            $cleanSenderName = $this->nullableTrimmed($senderName);
            $cleanSenderNote = $this->nullableTrimmed($senderNote);

            $payment = Payment::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $lockedOrder->company_id,
                    'order_id' => $lockedOrder->getKey(),
                    'account_id' => $mappedAccountId,
                    'company_bank_account_id' => $manualMethod->getKey(),
                    'payment_method' => $paymentMethod,
                    'gateway_mode' => PaymentGatewayMode::Manual,
                    'amount' => $normalizedAmount,
                    'gateway_fee_amount' => '0.0000',
                    'platform_fee_amount' => '0.0000',
                    'net_amount' => $normalizedAmount,
                    'paid_at' => null,
                    'proof_image_path' => $cleanProofPath,
                    'sender_name' => $cleanSenderName,
                    'sender_note' => $cleanSenderNote,
                    'proof_uploaded_at' => now(),
                    'status' => PaymentTransactionStatus::WaitingVerification,
                ]);

            OrderLog::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $lockedOrder->company_id,
                    'order_id' => $lockedOrder->getKey(),
                    'event' => 'manual_payment_proof_submitted',
                    'payload' => [
                        'payment_id' => $payment->getKey(),
                        'company_bank_account_id' => $manualMethod->getKey(),
                        'payment_method' => $paymentMethod->value,
                        'amount' => $normalizedAmount,
                        'proof_image_path' => $cleanProofPath,
                        'sender_name' => $cleanSenderName,
                        'sender_note' => $cleanSenderNote,
                    ],
                    'created_by' => null,
                ]);

            return $payment->refresh();
        });

        return $payment;
    }

    /**
     * Approve a waiting_verification manual payment, update order status, and dispatch OrderPaid once when settled.
     */
    public function approveManualPayment(Payment $payment, User $verifier, ?int $overrideAccountId = null): Payment
    {
        $dispatchOrderPaid = false;
        $orderId = (int) $payment->order_id;

        /** @var Payment $approvedPayment */
        $approvedPayment = DB::transaction(function () use (
            $payment,
            $verifier,
            $overrideAccountId,
            &$dispatchOrderPaid,
        ): Payment {
            $lockedPayment = Payment::query()
                ->withoutGlobalScope('company')
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedPayment instanceof Payment) {
                throw new DomainException('Payment record not found.');
            }

            if ($lockedPayment->status !== PaymentTransactionStatus::WaitingVerification) {
                throw new DomainException('Only payments waiting verification can be approved.');
            }

            $lockedOrder = Order::query()
                ->withoutGlobalScope('company')
                ->whereKey($lockedPayment->order_id)
                ->lockForUpdate()
                ->first();

            if (! $lockedOrder instanceof Order || (int) $lockedOrder->company_id !== (int) $lockedPayment->company_id) {
                throw new DomainException('Associated order not found or belongs to another tenant.');
            }

            if ($lockedOrder->order_status === OrderStatus::Cancelled) {
                throw new DomainException('Cannot approve payment for a cancelled order.');
            }

            if (in_array($lockedOrder->payment_status, [PaymentStatus::Paid, PaymentStatus::Refunded], true)) {
                throw new DomainException('Order has already been settled or refunded.');
            }

            $targetAccountId = $lockedPayment->account_id !== null ? (int) $lockedPayment->account_id : null;

            if ($overrideAccountId !== null) {
                $validOverride = $this->resolveValidCompanyAccountId((int) $lockedPayment->company_id, $overrideAccountId);

                if ($validOverride === null) {
                    throw new InvalidArgumentException('Override accounting account does not belong to the payment company.');
                }

                $targetAccountId = $validOverride;
            }

            $existingPaid = $this->sumPaidPayments((int) $lockedOrder->getKey());
            $paymentAmount = bcadd((string) $lockedPayment->amount, '0', self::MONEY_SCALE);
            $newTotalPaid = bcadd($existingPaid, $paymentAmount, self::MONEY_SCALE);
            $grandTotal = bcadd((string) $lockedOrder->grand_total, '0', self::MONEY_SCALE);

            if (bccomp($newTotalPaid, $grandTotal, self::MONEY_SCALE) > 0) {
                throw new DomainException('Approving this payment would exceed the order grand total.');
            }

            $now = now();
            $wasOrderPaid = $lockedOrder->payment_status === PaymentStatus::Paid;

            $lockedPayment->update([
                'status' => PaymentTransactionStatus::Paid,
                'paid_at' => $now,
                'verified_by' => $verifier->getKey(),
                'verified_at' => $now,
                'account_id' => $targetAccountId,
            ]);

            $isFullyPaid = bccomp($newTotalPaid, $grandTotal, self::MONEY_SCALE) >= 0;

            $lockedOrder->update([
                'payment_status' => $isFullyPaid ? PaymentStatus::Paid : PaymentStatus::Partial,
            ]);

            OrderLog::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $lockedOrder->company_id,
                    'order_id' => $lockedOrder->getKey(),
                    'event' => 'manual_payment_approved',
                    'payload' => [
                        'payment_id' => $lockedPayment->getKey(),
                        'amount' => $paymentAmount,
                        'total_paid' => $newTotalPaid,
                        'account_id' => $targetAccountId,
                        'payment_status' => $isFullyPaid ? PaymentStatus::Paid->value : PaymentStatus::Partial->value,
                    ],
                    'created_by' => $verifier->getKey(),
                ]);

            $dispatchOrderPaid = ! $wasOrderPaid && $isFullyPaid;

            return $lockedPayment->refresh();
        });

        if ($dispatchOrderPaid) {
            $freshOrder = Order::query()
                ->withoutGlobalScope('company')
                ->with(['items.variant.product', 'payments', 'branch', 'company'])
                ->find($orderId);

            if ($freshOrder instanceof Order) {
                OrderPaid::dispatch($freshOrder, $approvedPayment);
            }
        }

        return $approvedPayment;
    }

    /**
     * Reject a waiting_verification manual payment with a mandatory reason so the customer may re-upload proof.
     */
    public function rejectManualPayment(Payment $payment, User $verifier, string $reason): Payment
    {
        $cleanReason = trim($reason);

        if ($cleanReason === '') {
            throw new InvalidArgumentException('Rejection reason is required.');
        }

        /** @var Payment $rejectedPayment */
        $rejectedPayment = DB::transaction(function () use ($payment, $verifier, $cleanReason): Payment {
            $lockedPayment = Payment::query()
                ->withoutGlobalScope('company')
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedPayment instanceof Payment) {
                throw new DomainException('Payment record not found.');
            }

            if ($lockedPayment->status !== PaymentTransactionStatus::WaitingVerification) {
                throw new DomainException('Only payments waiting verification can be rejected.');
            }

            $lockedOrder = Order::query()
                ->withoutGlobalScope('company')
                ->whereKey($lockedPayment->order_id)
                ->lockForUpdate()
                ->first();

            if (! $lockedOrder instanceof Order || (int) $lockedOrder->company_id !== (int) $lockedPayment->company_id) {
                throw new DomainException('Associated order not found or belongs to another tenant.');
            }

            $lockedPayment->update([
                'status' => PaymentTransactionStatus::Rejected,
                'verified_by' => $verifier->getKey(),
                'verified_at' => now(),
                'rejection_reason' => $cleanReason,
            ]);

            OrderLog::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $lockedOrder->company_id,
                    'order_id' => $lockedOrder->getKey(),
                    'event' => 'manual_payment_rejected',
                    'payload' => [
                        'payment_id' => $lockedPayment->getKey(),
                        'amount' => bcadd((string) $lockedPayment->amount, '0', self::MONEY_SCALE),
                        'rejection_reason' => $cleanReason,
                    ],
                    'created_by' => $verifier->getKey(),
                ]);

            return $lockedPayment->refresh();
        });

        return $rejectedPayment;
    }

    /**
     * Verify SHA-512 signature strictly for tenant-owned BYOG Midtrans webhooks, log raw payloads, and settle idempotently.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleMidtransWebhook(array $payload, ?Company $scopedTenantCompany = null): Payment
    {
        if (! $scopedTenantCompany instanceof Company) {
            throw new InvalidMidtransSignatureException('Tenant Midtrans webhook requires a scoped tenant company (BYOG own_midtrans).');
        }

        $orderNumber = trim((string) ($payload['order_id'] ?? ''));
        $statusCode = (string) ($payload['status_code'] ?? '');
        $rawGrossAmount = (string) ($payload['gross_amount'] ?? '');
        $signatureKey = (string) ($payload['signature_key'] ?? '');
        $transactionStatus = strtolower(trim((string) ($payload['transaction_status'] ?? '')));

        if ($orderNumber === '' || $statusCode === '' || $rawGrossAmount === '' || $signatureKey === '') {
            throw new InvalidArgumentException('Incomplete Midtrans webhook payload.');
        }

        $order = $this->resolveOrderForWebhook($orderNumber, $scopedTenantCompany);

        if (! $order instanceof Order) {
            throw new DomainException("Order [{$orderNumber}] not found for Midtrans webhook.");
        }

        $company = Company::query()->findOrFail($order->company_id);

        try {
            $credentials = $this->paymentGatewayResolver->resolveForCompany($company);
        } catch (DomainException $exception) {
            throw new InvalidMidtransSignatureException($exception->getMessage(), previous: $exception);
        }

        if ($credentials->gatewayOwner !== GatewayOwner::Tenant) {
            throw new InvalidMidtransSignatureException('Company is not configured for tenant-owned BYOG Midtrans webhooks.');
        }

        $expectedSignature = hash('sha512', $orderNumber.$statusCode.$rawGrossAmount.$credentials->serverKey);

        if (! hash_equals($expectedSignature, $signatureKey)) {
            throw new InvalidMidtransSignatureException('Invalid Midtrans webhook signature.');
        }

        $gatewayReference = trim((string) ($payload['transaction_id'] ?? $orderNumber));
        $normalizedGrossAmount = $this->normalizePositiveMoney($rawGrossAmount, 'gross_amount');
        $gatewayFeeAmount = $this->normalizeNonNegativeMoney((string) ($payload['gateway_fee_amount'] ?? '0.0000'), 'gateway_fee_amount');
        $paymentMethod = $this->mapMidtransPaymentType((string) ($payload['payment_type'] ?? ''));

        /** @var Payment $payment */
        $payment = DB::transaction(function () use (
            $order,
            $orderNumber,
            $payload,
            $gatewayReference,
            $paymentMethod,
            $normalizedGrossAmount,
            $gatewayFeeAmount,
        ): Payment {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()
                ->withoutGlobalScope('company')
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            /** Always record immutable raw webhook payload in trx_order_logs before processing. */
            OrderLog::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $lockedOrder->company_id,
                    'order_id' => $lockedOrder->getKey(),
                    'event' => 'midtrans_webhook_received',
                    'payload' => $payload,
                    'created_by' => null,
                ]);

            $existingPayment = $this->findExistingMidtransPayment(
                companyId: (int) $lockedOrder->company_id,
                orderId: (int) $lockedOrder->getKey(),
                gatewayReference: $gatewayReference,
                orderNumber: $orderNumber,
            );

            if (! $existingPayment instanceof Payment) {
                $existingPayment = Payment::query()
                    ->withoutGlobalScope('company')
                    ->create([
                        'company_id' => $lockedOrder->company_id,
                        'order_id' => $lockedOrder->getKey(),
                        'account_id' => null,
                        'payment_method' => $paymentMethod,
                        'gateway_mode' => PaymentGatewayMode::OwnMidtrans,
                        'amount' => $normalizedGrossAmount,
                        'gateway_fee_amount' => $gatewayFeeAmount,
                        'platform_fee_amount' => '0.0000',
                        'net_amount' => bcsub($normalizedGrossAmount, $gatewayFeeAmount, self::MONEY_SCALE),
                        'paid_at' => null,
                        'gateway_reference' => $gatewayReference,
                        'status' => PaymentTransactionStatus::Pending,
                    ]);
            }

            return $existingPayment;
        });

        return $this->applyMidtransPayload($payment, $payload, 'webhook');
    }

    /**
     * Actively query Midtrans Status API for a pending BYOG payment and apply any settlement/failure transitions idempotently.
     */
    public function syncPaymentStatusFromMidtrans(Payment $payment): Payment
    {
        $currentPayment = $payment->fresh() ?? $payment;

        if ($currentPayment->gateway_mode !== PaymentGatewayMode::OwnMidtrans) {
            throw new DomainException('Sinkronisasi status Midtrans hanya berlaku untuk pembayaran gateway own_midtrans.');
        }

        if ($currentPayment->status === PaymentTransactionStatus::Paid) {
            return $currentPayment;
        }

        $company = Company::query()->findOrFail($currentPayment->company_id);
        $credentials = $this->paymentGatewayResolver->resolveForCompany($company);

        if ($credentials->gatewayOwner !== GatewayOwner::Tenant) {
            throw new DomainException('Company is not configured for tenant-owned BYOG Midtrans gateway.');
        }

        $order = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $currentPayment->company_id)
            ->find($currentPayment->order_id);

        $gatewayReference = $this->nullableTrimmed($currentPayment->gateway_reference)
            ?? $this->nullableTrimmed($order?->order_number);

        if ($gatewayReference === null) {
            throw new DomainException('Referensi gateway pembayaran Midtrans tidak ditemukan.');
        }

        $coreBaseUrl = $this->paymentGatewayResolver->resolveCoreBaseUrl($credentials->isProduction);

        try {
            $response = Http::withBasicAuth($credentials->serverKey, '')
                ->acceptJson()
                ->timeout(10)
                ->get("{$coreBaseUrl}/{$gatewayReference}/status");
        } catch (Throwable $exception) {
            throw new DomainException('Gagal menghubungi Midtrans Status API: '.$exception->getMessage(), previous: $exception);
        }

        $responseJson = $response->json();

        /** Midtrans returns HTTP 404 or JSON status_code 404 when customer opened Snap but has not selected a method yet. */
        if ($response->status() === 404 || (is_array($responseJson) && (string) ($responseJson['status_code'] ?? '') === '404')) {
            return $currentPayment;
        }

        if (in_array($response->status(), [401, 403], true)) {
            throw new DomainException("Autentikasi Server Key Midtrans tenant ditolak (HTTP {$response->status()}). Periksa konfigurasi BYOG Anda.");
        }

        if ($response->failed() || ! is_array($responseJson) || ! filled($responseJson['transaction_status'] ?? null)) {
            throw new DomainException("Midtrans Status API mengembalikan respon tidak valid (HTTP {$response->status()}).");
        }

        return $this->applyMidtransPayload($currentPayment, $responseJson, 'active_sync');
    }

    /**
     * Apply a verified Midtrans webhook or Status API payload onto a payment and order inside a pessimistic lock.
     *
     * @param  array<string, mixed>  $payload
     */
    private function applyMidtransPayload(Payment $payment, array $payload, string $source): Payment
    {
        $transactionStatus = strtolower(trim((string) ($payload['transaction_status'] ?? '')));
        $targetTransactionStatus = $this->mapMidtransTransactionStatus(
            $transactionStatus,
            isset($payload['fraud_status']) ? (string) $payload['fraud_status'] : null,
        );
        $rawGrossAmount = trim((string) ($payload['gross_amount'] ?? ''));
        $gatewayFeeAmount = $this->normalizeNonNegativeMoney((string) ($payload['gateway_fee_amount'] ?? '0.0000'), 'gateway_fee_amount');
        $rawPaymentType = trim((string) ($payload['payment_type'] ?? ''));

        $dispatchOrderPaid = false;
        $orderId = (int) $payment->order_id;

        /** @var Payment $updatedPayment */
        $updatedPayment = DB::transaction(function () use (
            $payment,
            $payload,
            $source,
            $transactionStatus,
            $targetTransactionStatus,
            $rawGrossAmount,
            $gatewayFeeAmount,
            $rawPaymentType,
            &$dispatchOrderPaid,
        ): Payment {
            /** @var Payment $lockedPayment */
            $lockedPayment = Payment::query()
                ->withoutGlobalScope('company')
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()
                ->withoutGlobalScope('company')
                ->whereKey($lockedPayment->order_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($source !== 'webhook') {
                OrderLog::query()
                    ->withoutGlobalScope('company')
                    ->create([
                        'company_id' => $lockedOrder->company_id,
                        'order_id' => $lockedOrder->getKey(),
                        'event' => 'midtrans_status_synced',
                        'payload' => $payload,
                        'created_by' => null,
                    ]);
            }

            /** Enforce idempotency: never re-settle or re-dispatch once payment is already paid. */
            if ($lockedPayment->status === PaymentTransactionStatus::Paid) {
                return $lockedPayment;
            }

            $normalizedGrossAmount = $rawGrossAmount !== ''
                ? $this->normalizePositiveMoney($rawGrossAmount, 'gross_amount')
                : $this->normalizePositiveMoney((string) $lockedPayment->amount, 'amount');

            if (bccomp($gatewayFeeAmount, $normalizedGrossAmount, self::MONEY_SCALE) > 0) {
                throw new InvalidArgumentException('Midtrans gateway fee cannot exceed the gross payment amount.');
            }

            $paymentMethod = $rawPaymentType !== ''
                ? $this->mapMidtransPaymentType($rawPaymentType)
                : $lockedPayment->payment_method;

            if ($targetTransactionStatus === PaymentTransactionStatus::Paid) {
                $gatewayReference = $this->nullableTrimmed(isset($payload['transaction_id']) ? (string) $payload['transaction_id'] : null)
                    ?? $this->nullableTrimmed($lockedPayment->gateway_reference)
                    ?? $lockedOrder->order_number;

                $netAmount = bcsub($normalizedGrossAmount, $gatewayFeeAmount, self::MONEY_SCALE);
                $wasOrderPaid = $lockedOrder->payment_status === PaymentStatus::Paid;

                $lockedPayment->update([
                    'payment_method' => $paymentMethod,
                    'gateway_mode' => PaymentGatewayMode::OwnMidtrans,
                    'amount' => $normalizedGrossAmount,
                    'gateway_fee_amount' => $gatewayFeeAmount,
                    'platform_fee_amount' => '0.0000',
                    'net_amount' => $netAmount,
                    'paid_at' => now(),
                    'gateway_reference' => $gatewayReference,
                    'status' => PaymentTransactionStatus::Paid,
                ]);

                $totalPaid = $this->sumPaidPayments((int) $lockedOrder->getKey());
                $grandTotal = bcadd((string) $lockedOrder->grand_total, '0', self::MONEY_SCALE);
                $isFullyPaid = bccomp($totalPaid, $grandTotal, self::MONEY_SCALE) >= 0;

                $orderUpdates = [
                    'payment_status' => $isFullyPaid ? PaymentStatus::Paid : PaymentStatus::Partial,
                ];

                /** Automatically complete POS orders once fully paid while leaving invoice fulfillment explicit. */
                if ($isFullyPaid && $lockedOrder->channel === OrderChannel::Pos && $lockedOrder->order_status === OrderStatus::Pending) {
                    $orderUpdates['order_status'] = OrderStatus::Completed;
                }

                $lockedOrder->update($orderUpdates);

                OrderLog::query()
                    ->withoutGlobalScope('company')
                    ->create([
                        'company_id' => $lockedOrder->company_id,
                        'order_id' => $lockedOrder->getKey(),
                        'event' => 'midtrans_payment_settled',
                        'payload' => [
                            'source' => $source,
                            'payment_id' => $lockedPayment->getKey(),
                            'gateway_reference' => $gatewayReference,
                            'transaction_status' => $transactionStatus,
                            'amount' => $normalizedGrossAmount,
                        ],
                        'created_by' => null,
                    ]);

                $dispatchOrderPaid = ! $wasOrderPaid && $isFullyPaid;

                return $lockedPayment->refresh();
            }

            if ($targetTransactionStatus === PaymentTransactionStatus::Failed) {
                $lockedPayment->update([
                    'status' => PaymentTransactionStatus::Failed,
                ]);

                OrderLog::query()
                    ->withoutGlobalScope('company')
                    ->create([
                        'company_id' => $lockedOrder->company_id,
                        'order_id' => $lockedOrder->getKey(),
                        'event' => 'midtrans_payment_failed',
                        'payload' => [
                            'source' => $source,
                            'payment_id' => $lockedPayment->getKey(),
                            'transaction_status' => $transactionStatus,
                        ],
                        'created_by' => null,
                    ]);

                return $lockedPayment->refresh();
            }

            $expiryUpdate = $this->parseMidtransExpiryTime($payload['expiry_time'] ?? null);

            if ($expiryUpdate instanceof Carbon) {
                $lockedPayment->update(['expires_at' => $expiryUpdate]);
            }

            return $lockedPayment->refresh();
        });

        if ($dispatchOrderPaid) {
            $freshOrder = Order::query()
                ->withoutGlobalScope('company')
                ->with(['items.variant.product', 'payments', 'branch', 'company'])
                ->find($orderId);

            if ($freshOrder instanceof Order) {
                OrderPaid::dispatch($freshOrder, $updatedPayment);
            }
        }

        return $updatedPayment;
    }

    /**
     * Parse optional Midtrans expiry_time timestamp safely without failing active sync on unexpected formats.
     */
    private function parseMidtransExpiryTime(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse(trim($value));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Cancel an unpaid online order, mark pending Midtrans payments failed (with best-effort Core API cancel), and restore voucher usage.
     */
    public function cancelPendingOnlineOrder(Order $order, ?User $actor = null, ?string $reason = null): Order
    {
        return DB::transaction(function () use ($order, $actor, $reason): Order {
            $lockedOrder = Order::query()
                ->withoutGlobalScope('company')
                ->lockForUpdate()
                ->findOrFail($order->getKey());

            if (
                $lockedOrder->payment_status === PaymentStatus::Paid
                || $lockedOrder->payment_status === PaymentStatus::Refunded
                || $lockedOrder->order_status === OrderStatus::Completed
            ) {
                throw new DomainException('Paid or completed orders cannot be cancelled.');
            }

            if ($lockedOrder->order_status === OrderStatus::Cancelled) {
                throw new DomainException('Order is already cancelled.');
            }

            $pendingPayments = Payment::query()
                ->withoutGlobalScope('company')
                ->where('order_id', $lockedOrder->getKey())
                ->where('status', PaymentTransactionStatus::Pending->value)
                ->where('gateway_mode', PaymentGatewayMode::OwnMidtrans->value)
                ->lockForUpdate()
                ->get();

            $company = Company::query()->find($lockedOrder->company_id);
            $credentials = null;
            $coreBaseUrl = null;

            if ($company instanceof Company) {
                try {
                    $credentials = $this->paymentGatewayResolver->resolveForCompany($company);
                    $coreBaseUrl = $this->paymentGatewayResolver->resolveCoreBaseUrl($credentials->isProduction);
                } catch (Throwable) {
                    $credentials = null;
                    $coreBaseUrl = null;
                }
            }

            $cancelledReferences = [];

            foreach ($pendingPayments as $pendingPayment) {
                $gatewayReference = trim((string) ($pendingPayment->gateway_reference ?? ''));

                if ($gatewayReference !== '' && $credentials !== null && $coreBaseUrl !== null) {
                    try {
                        Http::withBasicAuth($credentials->serverKey, '')
                            ->acceptJson()
                            ->asJson()
                            ->timeout(10)
                            ->post("{$coreBaseUrl}/{$gatewayReference}/cancel");
                    } catch (Throwable) {
                        // Ignore Midtrans cancel network/404 errors when Snap method was not yet selected.
                    }

                    $cancelledReferences[] = $gatewayReference;
                }

                $pendingPayment->update([
                    'status' => PaymentTransactionStatus::Failed,
                ]);
            }

            $orderVouchers = OrderVoucher::query()
                ->withoutGlobalScope('company')
                ->where('order_id', $lockedOrder->getKey())
                ->get();

            foreach ($orderVouchers as $orderVoucher) {
                $voucher = Voucher::query()
                    ->withoutGlobalScope('company')
                    ->lockForUpdate()
                    ->find($orderVoucher->voucher_id);

                if ($voucher instanceof Voucher && $voucher->used_count > 0) {
                    $voucher->decrement('used_count');
                }
            }

            $lockedOrder->update([
                'order_status' => OrderStatus::Cancelled,
            ]);

            OrderLog::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $lockedOrder->company_id,
                    'order_id' => $lockedOrder->getKey(),
                    'event' => 'order_cancelled_by_cashier',
                    'payload' => [
                        'actor_id' => $actor?->getKey(),
                        'actor_name' => $actor?->name,
                        'reason' => $this->nullableTrimmed($reason),
                        'cancelled_references' => $cancelledReferences,
                    ],
                    'created_at' => now(),
                ]);

            return $lockedOrder->refresh();
        });
    }

    /**
     * Cancel a single customer-facing pending BYOG Midtrans payment without cancelling the parent order.
     */
    public function cancelPendingMidtransPayment(Payment $payment, ?string $reason = null): Payment
    {
        return DB::transaction(function () use ($payment, $reason): Payment {
            $lockedPayment = Payment::query()
                ->withoutGlobalScope('company')
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedPayment instanceof Payment) {
                throw new DomainException('Data pembayaran tidak ditemukan.');
            }

            if ($lockedPayment->gateway_mode !== PaymentGatewayMode::OwnMidtrans) {
                throw new DomainException('Hanya pembayaran Midtrans BYOG yang dapat dibatalkan melalui aksi ini.');
            }

            if ($lockedPayment->status !== PaymentTransactionStatus::Pending) {
                throw new DomainException('Hanya pembayaran Midtrans berstatus menunggu yang dapat dibatalkan.');
            }

            $company = Company::query()->find($lockedPayment->company_id);
            $gatewayReference = $this->nullableTrimmed($lockedPayment->gateway_reference);

            /** Call Midtrans Core API cancel strictly with tenant BYOG server key; never fallback to Platform key. */
            if ($company instanceof Company && $gatewayReference !== null) {
                try {
                    $credentials = $this->paymentGatewayResolver->resolveForCompany($company);
                    $coreBaseUrl = $this->paymentGatewayResolver->resolveCoreBaseUrl($credentials->isProduction);

                    Http::withBasicAuth($credentials->serverKey, '')
                        ->acceptJson()
                        ->asJson()
                        ->timeout(10)
                        ->post("{$coreBaseUrl}/{$gatewayReference}/cancel");
                } catch (Throwable) {
                    // Best-effort Midtrans cancellation so local cancellation succeeds on network/404/412 responses.
                }
            }

            $lockedPayment->update([
                'status' => PaymentTransactionStatus::Failed,
            ]);

            OrderLog::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $lockedPayment->company_id,
                    'order_id' => $lockedPayment->order_id,
                    'event' => 'midtrans_payment_cancelled_by_customer',
                    'payload' => [
                        'payment_id' => $lockedPayment->getKey(),
                        'gateway_reference' => $lockedPayment->gateway_reference,
                        'payment_channel' => $lockedPayment->payment_channel,
                        'reason' => $this->nullableTrimmed($reason),
                    ],
                    'created_by' => null,
                ]);

            return $lockedPayment->refresh();
        });
    }

    /**
     * Resolve the target order from Midtrans order_id within the scoped tenant company.
     */
    private function resolveOrderForWebhook(string $orderNumber, Company $scopedTenantCompany): ?Order
    {
        $directOrder = Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $scopedTenantCompany->getKey())
            ->where('order_number', $orderNumber)
            ->first();

        if ($directOrder instanceof Order) {
            return $directOrder;
        }

        if (preg_match('/^(.+)-P\d+$/', $orderNumber, $matches) === 1) {
            $baseOrder = Order::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $scopedTenantCompany->getKey())
                ->where('order_number', $matches[1])
                ->first();

            if ($baseOrder instanceof Order) {
                return $baseOrder;
            }
        }

        $matchedPayment = Payment::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $scopedTenantCompany->getKey())
            ->where('gateway_reference', $orderNumber)
            ->first();

        if (! $matchedPayment instanceof Payment) {
            return null;
        }

        return Order::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $scopedTenantCompany->getKey())
            ->find($matchedPayment->order_id);
    }

    /**
     * Locate an existing Midtrans payment by transaction_id reference or pending order_id fallback.
     */
    private function findExistingMidtransPayment(
        int $companyId,
        int $orderId,
        string $gatewayReference,
        string $orderNumber,
    ): ?Payment {
        $byReference = Payment::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('order_id', $orderId)
            ->where('gateway_reference', $gatewayReference)
            ->lockForUpdate()
            ->first();

        if ($byReference instanceof Payment || $orderNumber === $gatewayReference) {
            return $byReference;
        }

        return Payment::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('order_id', $orderId)
            ->where('gateway_reference', $orderNumber)
            ->where('status', PaymentTransactionStatus::Pending->value)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Sum all paid payment amounts for the given order with strict bcmath scale 4 precision.
     */
    private function sumPaidPayments(int $orderId): string
    {
        $amounts = Payment::query()
            ->withoutGlobalScope('company')
            ->where('order_id', $orderId)
            ->where('status', PaymentTransactionStatus::Paid->value)
            ->pluck('amount');

        $total = '0.0000';
        foreach ($amounts as $amount) {
            $total = bcadd($total, bcadd((string) $amount, '0', self::MONEY_SCALE), self::MONEY_SCALE);
        }

        return $total;
    }

    /**
     * Verify an optional accounting account ID belongs to the target company before associating it.
     */
    private function resolveValidCompanyAccountId(int $companyId, ?int $candidateAccountId): ?int
    {
        if ($candidateAccountId === null) {
            return null;
        }

        $exists = Account::query()
            ->withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->whereKey($candidateAccountId)
            ->exists();

        return $exists ? $candidateAccountId : null;
    }

    /**
     * Map Midtrans payment_type string to internal PaymentMethod enum.
     */
    private function mapMidtransPaymentType(string $paymentType): PaymentMethod
    {
        return match (strtolower(trim($paymentType))) {
            'qris', 'gopay', 'shopeepay' => PaymentMethod::Qris,
            'bank_transfer', 'echannel', 'permata', 'bca_va', 'bni_va', 'bri_va', 'cimb_va' => PaymentMethod::Va,
            default => PaymentMethod::Transfer,
        };
    }

    /**
     * Map Midtrans transaction_status and fraud_status to PaymentTransactionStatus enum.
     */
    private function mapMidtransTransactionStatus(string $transactionStatus, ?string $fraudStatus): PaymentTransactionStatus
    {
        if ($transactionStatus === 'settlement') {
            return PaymentTransactionStatus::Paid;
        }

        if ($transactionStatus === 'capture') {
            $normalizedFraud = strtolower(trim((string) ($fraudStatus ?? 'accept')));

            return $normalizedFraud === 'accept'
                ? PaymentTransactionStatus::Paid
                : PaymentTransactionStatus::Pending;
        }

        if (in_array($transactionStatus, ['deny', 'cancel', 'expire', 'failure'], true)) {
            return PaymentTransactionStatus::Failed;
        }

        if (in_array($transactionStatus, ['refund', 'partial_refund'], true)) {
            return PaymentTransactionStatus::Refunded;
        }

        return PaymentTransactionStatus::Pending;
    }

    /**
     * Validate numeric decimal syntax and ensure the monetary amount is strictly positive.
     */
    private function normalizePositiveMoney(string $value, string $field): string
    {
        $normalized = $this->normalizeNonNegativeMoney($value, $field);

        if (bccomp($normalized, '0.0000', self::MONEY_SCALE) <= 0) {
            throw new InvalidArgumentException("The {$field} must be greater than zero.");
        }

        return $normalized;
    }

    /**
     * Validate numeric decimal syntax and ensure the monetary amount is non-negative.
     */
    private function normalizeNonNegativeMoney(string $value, string $field): string
    {
        $trimmed = trim($value);

        if (! preg_match('/^-?\d+(\.\d+)?$/', $trimmed)) {
            throw new InvalidArgumentException("Invalid decimal format for {$field}.");
        }

        $normalized = bcadd($trimmed, '0', self::MONEY_SCALE);

        if (bccomp($normalized, '0.0000', self::MONEY_SCALE) < 0) {
            throw new InvalidArgumentException("The {$field} cannot be negative.");
        }

        return $normalized;
    }

    /**
     * Trim an optional string value and convert blank strings to null.
     */
    private function nullableTrimmed(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
