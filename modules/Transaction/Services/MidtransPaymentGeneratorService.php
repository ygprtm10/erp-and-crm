<?php

declare(strict_types=1);

namespace Modules\Transaction\Services;

use App\Models\Company;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Platform\Data\MidtransCredentials;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Services\PaymentGatewayResolver;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentGatewayMode;
use Modules\Transaction\Enums\PaymentMethod;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Enums\PaymentTransactionStatus;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderLog;
use Modules\Transaction\Models\Payment;
use RuntimeException;
use Throwable;

/**
 * Generates tenant-owned BYOG Midtrans Snap and Core API (QRIS & Virtual Account) pending payments synchronized with OrderPaymentService.
 */
class MidtransPaymentGeneratorService
{
    private const MONEY_SCALE = 4;

    /**
     * Inject Platform PaymentGatewayResolver for resolving tenant-owned BYOG Midtrans credentials and endpoints.
     */
    public function __construct(
        private readonly PaymentGatewayResolver $paymentGatewayResolver,
    ) {}

    /**
     * Determine whether online BYOG Midtrans payment generation is configured for the given company.
     */
    public function isAvailableForCompany(Company $company): bool
    {
        try {
            $this->paymentGatewayResolver->resolveForCompany($company);

            return true;
        } catch (DomainException) {
            return false;
        }
    }

    /**
     * Generate a pending BYOG Midtrans Snap payment link for an unpaid or partially paid order.
     */
    public function generateSnapPayment(
        Order $order,
        ?string $amount = null,
        string|MidtransCoreChannel|null $selectedChannel = null,
    ): Payment {
        $channelEnum = $this->resolveOptionalSnapChannel($selectedChannel);

        return DB::transaction(function () use ($order, $amount, $channelEnum): Payment {
            $lockedOrder = $this->lockOrderForGeneration($order);
            $company = Company::query()->findOrFail($lockedOrder->company_id);
            $credentials = $this->paymentGatewayResolver->resolveForCompany($company);

            $this->assertTenantModeAndChannelAllowed($company, MidtransPaymentMode::Snap, $channelEnum);

            /** Block duplicate Snap creation while an unexpired pending BYOG Midtrans attempt is active. */
            $activePendingPayment = Payment::query()
                ->withoutGlobalScope('company')
                ->where('order_id', $lockedOrder->getKey())
                ->where('gateway_mode', PaymentGatewayMode::OwnMidtrans->value)
                ->where('status', PaymentTransactionStatus::Pending->value)
                ->where(static function ($query): void {
                    $query->whereNull('expires_at')
                        ->orWhere('expires_at', '>', now());
                })
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($activePendingPayment instanceof Payment) {
                throw new DomainException('Masih terdapat pembayaran Midtrans aktif yang belum kedaluwarsa. Selesaikan atau batalkan pembayaran aktif terlebih dahulu.');
            }

            $byogConfig = $this->paymentGatewayResolver->resolveTenantByogConfig($company);
            $expiryMinutes = (int) ($byogConfig['expiry_minutes'] ?? 15);
            $now = now();
            $expiresAt = $now->copy()->addMinutes($expiryMinutes);

            $targetAmount = $this->resolveTargetAmount($lockedOrder, $amount);
            $midtransOrderId = $this->buildMidtransOrderId($lockedOrder);

            $snapBaseUrl = $this->paymentGatewayResolver->resolveSnapBaseUrl($credentials->isProduction);
            $snapPayload = $this->buildSnapPayload(
                order: $lockedOrder,
                midtransOrderId: $midtransOrderId,
                amount: $targetAmount,
                channel: $channelEnum,
                expiryMinutes: $expiryMinutes,
                startTime: $now,
            );

            $response = Http::withBasicAuth($credentials->serverKey, '')
                ->acceptJson()
                ->asJson()
                ->timeout(15)
                ->post("{$snapBaseUrl}/transactions", $snapPayload);

            $responseJson = $response->json();

            if ($response->failed() || ! is_array($responseJson)) {
                throw new RuntimeException("Midtrans Snap API request failed with HTTP {$response->status()}.");
            }

            $snapToken = trim((string) ($responseJson['token'] ?? ''));
            $paymentUrl = trim((string) ($responseJson['redirect_url'] ?? ''));

            if ($snapToken === '' || $paymentUrl === '') {
                throw new RuntimeException('Midtrans Snap API response did not include token and redirect_url.');
            }

            $paymentChannelValue = $channelEnum?->value ?? 'snap';

            $payment = Payment::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $lockedOrder->company_id,
                    'order_id' => $lockedOrder->getKey(),
                    'account_id' => null,
                    'payment_method' => $this->resolvePaymentMethodForChannel($channelEnum),
                    'gateway_mode' => PaymentGatewayMode::OwnMidtrans,
                    'payment_mode' => MidtransPaymentMode::Snap,
                    'payment_channel' => $paymentChannelValue,
                    'amount' => $targetAmount,
                    'gateway_fee_amount' => '0.0000',
                    'platform_fee_amount' => '0.0000',
                    'net_amount' => $targetAmount,
                    'paid_at' => null,
                    'gateway_reference' => $midtransOrderId,
                    'payment_url' => $paymentUrl,
                    'snap_token' => $snapToken,
                    'qris_string' => null,
                    'qris_url' => null,
                    'va_bank' => null,
                    'va_number' => null,
                    'expires_at' => $expiresAt,
                    'status' => PaymentTransactionStatus::Pending,
                ]);

            $this->recordOrderPaymentLog($lockedOrder, 'midtrans_snap_generated', [
                'payment_id' => $payment->getKey(),
                'midtrans_order_id' => $midtransOrderId,
                'gateway_mode' => PaymentGatewayMode::OwnMidtrans->value,
                'payment_mode' => MidtransPaymentMode::Snap->value,
                'payment_channel' => $paymentChannelValue,
                'amount' => $targetAmount,
                'http_status' => $response->status(),
                'response' => $responseJson,
            ]);

            return $payment;
        });
    }

    /**
     * Generate a pending BYOG Midtrans Core API QRIS charge for an unpaid or partially paid order.
     */
    public function generateQrisPayment(Order $order, ?string $amount = null): Payment
    {
        return DB::transaction(function () use ($order, $amount): Payment {
            $lockedOrder = $this->lockOrderForGeneration($order);
            $company = Company::query()->findOrFail($lockedOrder->company_id);
            $credentials = $this->paymentGatewayResolver->resolveForCompany($company);

            $this->assertTenantModeAndChannelAllowed($company, MidtransPaymentMode::CoreApi, MidtransCoreChannel::Qris);

            $targetAmount = $this->resolveTargetAmount($lockedOrder, $amount);
            $midtransOrderId = $this->buildMidtransOrderId($lockedOrder);

            $coreBaseUrl = $this->paymentGatewayResolver->resolveCoreBaseUrl($credentials->isProduction);
            $corePayload = $this->buildQrisCorePayload($lockedOrder, $midtransOrderId, $targetAmount);

            $response = Http::withBasicAuth($credentials->serverKey, '')
                ->acceptJson()
                ->asJson()
                ->timeout(15)
                ->post("{$coreBaseUrl}/charge", $corePayload);

            $responseJson = $response->json();
            $midtransStatusCode = is_array($responseJson) ? (int) ($responseJson['status_code'] ?? $response->status()) : $response->status();

            if ($response->failed() || ! is_array($responseJson) || $midtransStatusCode >= 400) {
                throw new RuntimeException("Midtrans Core API QRIS charge failed with HTTP {$response->status()}.");
            }

            $gatewayReference = $this->extractGatewayReference($responseJson, $midtransOrderId);
            $qrImageUrl = $this->extractActionUrl($responseJson, 'generate-qr-code');
            $qrisString = trim((string) ($responseJson['qr_string'] ?? ''));

            if ($qrisString === '' && $qrImageUrl !== null) {
                $qrisString = $qrImageUrl;
            }

            if ($qrisString === '') {
                throw new RuntimeException('Midtrans Core API QRIS response did not include qr_string or QR code URL.');
            }

            $expiresAt = $this->parseExpiryTimestamp($responseJson['expiry_time'] ?? null);

            $payment = Payment::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $lockedOrder->company_id,
                    'order_id' => $lockedOrder->getKey(),
                    'account_id' => null,
                    'payment_method' => PaymentMethod::Qris,
                    'gateway_mode' => PaymentGatewayMode::OwnMidtrans,
                    'payment_mode' => MidtransPaymentMode::CoreApi,
                    'payment_channel' => MidtransCoreChannel::Qris->value,
                    'amount' => $targetAmount,
                    'gateway_fee_amount' => '0.0000',
                    'platform_fee_amount' => '0.0000',
                    'net_amount' => $targetAmount,
                    'paid_at' => null,
                    'gateway_reference' => $gatewayReference,
                    'payment_url' => $qrImageUrl,
                    'snap_token' => null,
                    'qris_string' => $qrisString,
                    'qris_url' => $qrImageUrl,
                    'va_bank' => null,
                    'va_number' => null,
                    'expires_at' => $expiresAt,
                    'status' => PaymentTransactionStatus::Pending,
                ]);

            $this->recordOrderPaymentLog($lockedOrder, 'midtrans_qris_generated', [
                'payment_id' => $payment->getKey(),
                'midtrans_order_id' => $midtransOrderId,
                'gateway_reference' => $gatewayReference,
                'gateway_mode' => PaymentGatewayMode::OwnMidtrans->value,
                'payment_mode' => MidtransPaymentMode::CoreApi->value,
                'payment_channel' => MidtransCoreChannel::Qris->value,
                'amount' => $targetAmount,
                'http_status' => $response->status(),
                'response' => $responseJson,
            ]);

            return $payment;
        });
    }

    /**
     * Generate a pending BYOG Midtrans Core API bank transfer Virtual Account charge for an unpaid or partially paid order.
     */
    public function generateVirtualAccountPayment(Order $order, MidtransCoreChannel $bankChannel, ?string $amount = null): Payment
    {
        if (! $bankChannel->isVirtualAccount()) {
            throw new InvalidArgumentException('Selected channel must be a bank Virtual Account channel.');
        }

        return DB::transaction(function () use ($order, $bankChannel, $amount): Payment {
            $lockedOrder = $this->lockOrderForGeneration($order);
            $company = Company::query()->findOrFail($lockedOrder->company_id);
            $credentials = $this->paymentGatewayResolver->resolveForCompany($company);

            $this->assertTenantModeAndChannelAllowed($company, MidtransPaymentMode::CoreApi, $bankChannel);

            $targetAmount = $this->resolveTargetAmount($lockedOrder, $amount);
            $midtransOrderId = $this->buildMidtransOrderId($lockedOrder);

            $coreBaseUrl = $this->paymentGatewayResolver->resolveCoreBaseUrl($credentials->isProduction);
            $corePayload = $this->buildVirtualAccountCorePayload($lockedOrder, $midtransOrderId, $targetAmount, $bankChannel);

            $response = Http::withBasicAuth($credentials->serverKey, '')
                ->acceptJson()
                ->asJson()
                ->timeout(15)
                ->post("{$coreBaseUrl}/charge", $corePayload);

            $responseJson = $response->json();
            $midtransStatusCode = is_array($responseJson) ? (int) ($responseJson['status_code'] ?? $response->status()) : $response->status();

            if ($response->failed() || ! is_array($responseJson) || $midtransStatusCode >= 400) {
                throw new RuntimeException("Midtrans Core API Virtual Account charge failed with HTTP {$response->status()}.");
            }

            $gatewayReference = $this->extractGatewayReference($responseJson, $midtransOrderId);
            [$vaBank, $vaNumber] = $this->extractVirtualAccountDetails($responseJson, $bankChannel);

            if ($vaNumber === '') {
                throw new RuntimeException('Midtrans Core API Virtual Account response did not include a VA number.');
            }

            $expiresAt = $this->parseExpiryTimestamp($responseJson['expiry_time'] ?? null, defaultHours: 24);

            $payment = Payment::query()
                ->withoutGlobalScope('company')
                ->create([
                    'company_id' => $lockedOrder->company_id,
                    'order_id' => $lockedOrder->getKey(),
                    'account_id' => null,
                    'payment_method' => PaymentMethod::Va,
                    'gateway_mode' => PaymentGatewayMode::OwnMidtrans,
                    'payment_mode' => MidtransPaymentMode::CoreApi,
                    'payment_channel' => $bankChannel->value,
                    'amount' => $targetAmount,
                    'gateway_fee_amount' => '0.0000',
                    'platform_fee_amount' => '0.0000',
                    'net_amount' => $targetAmount,
                    'paid_at' => null,
                    'gateway_reference' => $gatewayReference,
                    'payment_url' => null,
                    'snap_token' => null,
                    'qris_string' => null,
                    'qris_url' => null,
                    'va_bank' => $vaBank,
                    'va_number' => $vaNumber,
                    'expires_at' => $expiresAt,
                    'status' => PaymentTransactionStatus::Pending,
                ]);

            $this->recordOrderPaymentLog($lockedOrder, 'midtrans_va_generated', [
                'payment_id' => $payment->getKey(),
                'midtrans_order_id' => $midtransOrderId,
                'gateway_reference' => $gatewayReference,
                'gateway_mode' => PaymentGatewayMode::OwnMidtrans->value,
                'payment_mode' => MidtransPaymentMode::CoreApi->value,
                'payment_channel' => $bankChannel->value,
                'va_bank' => $vaBank,
                'va_number' => $vaNumber,
                'amount' => $targetAmount,
                'http_status' => $response->status(),
                'response' => $responseJson,
            ]);

            return $payment;
        });
    }

    /**
     * Lock the target order row and ensure it is eligible for generating an online payment.
     */
    private function lockOrderForGeneration(Order $order): Order
    {
        /** @var Order|null $lockedOrder */
        $lockedOrder = Order::query()
            ->withoutGlobalScope('company')
            ->with(['contact' => static fn ($query) => $query->withoutGlobalScope('company')])
            ->whereKey($order->getKey())
            ->lockForUpdate()
            ->first();

        if (! $lockedOrder instanceof Order) {
            throw new DomainException('Order not found.');
        }

        if ($lockedOrder->order_status === OrderStatus::Cancelled) {
            throw new DomainException('Cannot generate Midtrans payment for a cancelled order.');
        }

        if (in_array($lockedOrder->payment_status, [PaymentStatus::Paid, PaymentStatus::Refunded], true)) {
            throw new DomainException('Order has already been settled or refunded.');
        }

        return $lockedOrder;
    }

    /**
     * Enforce enabled BYOG Midtrans channels configured in company_settings.
     */
    private function assertTenantModeAndChannelAllowed(
        Company $company,
        MidtransPaymentMode $paymentMode,
        ?MidtransCoreChannel $coreChannel,
    ): void {
        $byogConfig = $this->paymentGatewayResolver->resolveTenantByogConfig($company);

        if (! $byogConfig['is_own_midtrans']) {
            throw new DomainException('Midtrans BYOG (own_midtrans) belum diaktifkan untuk tenant ini.');
        }

        if ($coreChannel instanceof MidtransCoreChannel) {
            $enabledChannels = $byogConfig['enabled_channels'];

            if (! in_array($coreChannel->value, $enabledChannels, true)) {
                throw new DomainException("Midtrans channel [{$coreChannel->value}] is not enabled in tenant BYOG settings.");
            }
        }
    }

    /**
     * Resolve an optional Snap Direct-to-Channel selection into a MidtransCoreChannel enum (null for 'all').
     */
    private function resolveOptionalSnapChannel(string|MidtransCoreChannel|null $selectedChannel): ?MidtransCoreChannel
    {
        if ($selectedChannel === null) {
            return null;
        }

        if ($selectedChannel instanceof MidtransCoreChannel) {
            return $selectedChannel;
        }

        $trimmed = trim($selectedChannel);

        if ($trimmed === '' || $trimmed === 'all' || $trimmed === 'snap') {
            return null;
        }

        $resolved = MidtransCoreChannel::tryFrom($trimmed);

        if (! $resolved instanceof MidtransCoreChannel) {
            throw new InvalidArgumentException("Unsupported Midtrans Snap channel [{$selectedChannel}].");
        }

        return $resolved;
    }

    /**
     * Map an optional Snap channel enum to a local PaymentMethod enum for ledger reporting.
     */
    private function resolvePaymentMethodForChannel(?MidtransCoreChannel $channel): PaymentMethod
    {
        return match (true) {
            $channel === MidtransCoreChannel::Qris, $channel === MidtransCoreChannel::Gopay => PaymentMethod::Qris,
            $channel instanceof MidtransCoreChannel && $channel->isVirtualAccount() => PaymentMethod::Va,
            default => PaymentMethod::Transfer,
        };
    }

    /**
     * Validate remaining unpaid balance and optional requested partial payment amount using bcmath.
     */
    private function resolveTargetAmount(Order $lockedOrder, ?string $requestedAmount): string
    {
        $paidAmounts = Payment::query()
            ->withoutGlobalScope('company')
            ->where('order_id', $lockedOrder->getKey())
            ->where('status', PaymentTransactionStatus::Paid->value)
            ->pluck('amount');

        $paidTotal = '0.0000';
        foreach ($paidAmounts as $paidAmount) {
            $paidTotal = bcadd($paidTotal, bcadd((string) $paidAmount, '0', self::MONEY_SCALE), self::MONEY_SCALE);
        }

        $grandTotal = bcadd((string) $lockedOrder->grand_total, '0', self::MONEY_SCALE);
        $remaining = bcsub($grandTotal, $paidTotal, self::MONEY_SCALE);

        if (bccomp($remaining, '0.0000', self::MONEY_SCALE) <= 0) {
            throw new DomainException('Order has no remaining unpaid balance.');
        }

        if ($requestedAmount === null || trim($requestedAmount) === '') {
            return $remaining;
        }

        $trimmed = trim($requestedAmount);

        if (! preg_match('/^\d+(\.\d+)?$/', $trimmed)) {
            throw new InvalidArgumentException('Invalid decimal format for payment amount.');
        }

        $normalized = bcadd($trimmed, '0', self::MONEY_SCALE);

        if (bccomp($normalized, '0.0000', self::MONEY_SCALE) <= 0) {
            throw new InvalidArgumentException('Payment amount must be greater than zero.');
        }

        if (bccomp($normalized, $remaining, self::MONEY_SCALE) > 0) {
            throw new DomainException('Payment amount exceeds the remaining unpaid order balance.');
        }

        return $normalized;
    }

    /**
     * Generate a Midtrans order_id compatible with OrderPaymentService::handleMidtransWebhook lookup.
     */
    private function buildMidtransOrderId(Order $lockedOrder): string
    {
        $attemptIndex = Payment::query()
            ->withoutGlobalScope('company')
            ->where('order_id', $lockedOrder->getKey())
            ->where('gateway_mode', '!=', PaymentGatewayMode::Manual->value)
            ->count();

        if ($attemptIndex === 0) {
            return $lockedOrder->order_number;
        }

        $nextAttempt = $attemptIndex + 1;

        while (true) {
            $candidate = "{$lockedOrder->order_number}-P{$nextAttempt}";
            $exists = Payment::query()
                ->withoutGlobalScope('company')
                ->where('company_id', $lockedOrder->company_id)
                ->where('gateway_reference', $candidate)
                ->exists();

            if (! $exists) {
                return $candidate;
            }

            $nextAttempt++;
        }
    }

    /**
     * Build the Midtrans Snap transaction request payload with optional single-channel Direct-to-Snap constraints.
     *
     * @return array<string, mixed>
     */
    private function buildSnapPayload(
        Order $order,
        string $midtransOrderId,
        string $amount,
        ?MidtransCoreChannel $channel = null,
        int $expiryMinutes = 15,
        ?CarbonInterface $startTime = null,
    ): array {
        $effectiveStart = $startTime ?? now();

        $payload = [
            'transaction_details' => [
                'order_id' => $midtransOrderId,
                'gross_amount' => (int) bcadd($amount, '0', 0),
            ],
            'customer_details' => $this->buildCustomerDetails($order),
            'expiry' => [
                'start_time' => $effectiveStart->format('Y-m-d H:i:s O'),
                'unit' => 'minutes',
                'duration' => max(5, min(1440, $expiryMinutes)),
            ],
        ];

        if ($channel instanceof MidtransCoreChannel) {
            $payload['enabled_payments'] = [$channel->toSnapCode()];

            if ($channel === MidtransCoreChannel::MandiriVa) {
                $payload['echannel'] = $channel->toEchannelPayload($order->order_number);
            }
        }

        return $payload;
    }

    /**
     * Build the Midtrans Core API /v2/charge QRIS request payload.
     *
     * @return array<string, mixed>
     */
    private function buildQrisCorePayload(Order $order, string $midtransOrderId, string $amount): array
    {
        return [
            'payment_type' => 'qris',
            'transaction_details' => [
                'order_id' => $midtransOrderId,
                'gross_amount' => (int) bcadd($amount, '0', 0),
            ],
            'qris' => [
                'acquirer' => 'gopay',
            ],
            'customer_details' => $this->buildCustomerDetails($order),
        ];
    }

    /**
     * Build the Midtrans Core API /v2/charge bank transfer or echannel Virtual Account request payload.
     *
     * @return array<string, mixed>
     */
    private function buildVirtualAccountCorePayload(
        Order $order,
        string $midtransOrderId,
        string $amount,
        MidtransCoreChannel $bankChannel,
    ): array {
        return array_merge([
            'transaction_details' => [
                'order_id' => $midtransOrderId,
                'gross_amount' => (int) bcadd($amount, '0', 0),
            ],
            'customer_details' => $this->buildCustomerDetails($order),
        ], $bankChannel->toCoreApiPayload($order->order_number));
    }

    /**
     * Build standardized customer_details array for Midtrans API requests.
     *
     * @return array{first_name: string, email: string, phone: string}
     */
    private function buildCustomerDetails(Order $order): array
    {
        return [
            'first_name' => Str::limit($order->contact?->name ?? 'Pelanggan', 50, ''),
            'email' => $order->contact?->email ?? 'customer@'.$order->company_id.'.local',
            'phone' => $order->contact?->phone ?? '',
        ];
    }

    /**
     * Extract transaction_id from Midtrans Core API response or fallback to midtrans order_id.
     *
     * @param  array<string, mixed>  $responseJson
     */
    private function extractGatewayReference(array $responseJson, string $fallbackOrderId): string
    {
        $gatewayReference = trim((string) ($responseJson['transaction_id'] ?? $fallbackOrderId));

        return $gatewayReference !== '' ? $gatewayReference : $fallbackOrderId;
    }

    /**
     * Extract bank code and Virtual Account number from Midtrans Core API va_numbers or permata_va_number.
     *
     * @param  array<string, mixed>  $responseJson
     * @return array{0: string, 1: string}
     */
    private function extractVirtualAccountDetails(array $responseJson, MidtransCoreChannel $bankChannel): array
    {
        $vaNumbers = $responseJson['va_numbers'] ?? null;

        if (is_array($vaNumbers) && isset($vaNumbers[0]) && is_array($vaNumbers[0])) {
            $bank = strtolower(trim((string) ($vaNumbers[0]['bank'] ?? $bankChannel->vaBankCode() ?? '')));
            $number = trim((string) ($vaNumbers[0]['va_number'] ?? ''));

            if ($number !== '') {
                return [$bank, $number];
            }
        }

        $permataVa = trim((string) ($responseJson['permata_va_number'] ?? ''));

        if ($permataVa !== '') {
            return ['permata', $permataVa];
        }

        $mandiriBillKey = trim((string) ($responseJson['bill_key'] ?? ''));

        if ($mandiriBillKey !== '') {
            $billerCode = trim((string) ($responseJson['biller_code'] ?? ''));

            return ['mandiri', $billerCode !== '' ? "{$billerCode}-{$mandiriBillKey}" : $mandiriBillKey];
        }

        return [strtolower((string) ($bankChannel->vaBankCode() ?? '')), ''];
    }

    /**
     * Extract a named action URL (e.g. generate-qr-code) from Midtrans Core API actions array.
     *
     * @param  array<string, mixed>  $responseJson
     */
    private function extractActionUrl(array $responseJson, string $actionName): ?string
    {
        $actions = $responseJson['actions'] ?? null;

        if (! is_array($actions)) {
            return null;
        }

        foreach ($actions as $action) {
            if (! is_array($action)) {
                continue;
            }

            if (($action['name'] ?? null) === $actionName && is_string($action['url'] ?? null) && trim($action['url']) !== '') {
                return trim($action['url']);
            }
        }

        return null;
    }

    /**
     * Parse Midtrans expiry_time timestamp safely or default to the provided duration from now.
     */
    private function parseExpiryTimestamp(mixed $expiryTime, int $defaultMinutes = 15, int $defaultHours = 0): CarbonInterface
    {
        if (is_string($expiryTime) && trim($expiryTime) !== '') {
            try {
                return Carbon::parse($expiryTime);
            } catch (Throwable) {
                return $defaultHours > 0 ? now()->addHours($defaultHours) : now()->addMinutes($defaultMinutes);
            }
        }

        return $defaultHours > 0 ? now()->addHours($defaultHours) : now()->addMinutes($defaultMinutes);
    }

    /**
     * Append an immutable audit entry in trx_order_logs for generated online payment attempts.
     *
     * @param  array<string, mixed>  $payload
     */
    private function recordOrderPaymentLog(Order $order, string $event, array $payload): void
    {
        OrderLog::query()
            ->withoutGlobalScope('company')
            ->create([
                'company_id' => $order->company_id,
                'order_id' => $order->getKey(),
                'event' => $event,
                'payload' => $payload,
                'created_by' => null,
            ]);
    }
}
