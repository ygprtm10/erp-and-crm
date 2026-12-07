<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Modules\Platform\Exceptions\InvalidMidtransSignatureException;
use Modules\Platform\Models\PlatformWebhookLog;
use Modules\Platform\Services\SaasMidtransWebhookService;
use Throwable;

/**
 * Thin HTTP controller delegating SaaS subscription Midtrans webhooks to SaasMidtransWebhookService and recording sanitized webhook logs.
 */
class SaasMidtransWebhookController
{
    /**
     * Sensitive keys stripped from stored webhook payloads so credentials are never persisted.
     *
     * @var list<string>
     */
    private const FORBIDDEN_PAYLOAD_KEYS = [
        'server_key',
        'midtrans_server_key',
        'password',
        'authorization',
    ];

    /**
     * Inject SaasMidtransWebhookService for signature verification and module activation.
     */
    public function __construct(
        private readonly SaasMidtransWebhookService $webhookService,
    ) {}

    /**
     * Handle incoming Platform Midtrans webhook notifications for SUB-* subscription orders.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $rawPayload = $request->all();
        $sanitizedPayload = $this->sanitizePayload($rawPayload);
        $orderId = isset($rawPayload['order_id']) && is_string($rawPayload['order_id'])
            ? trim($rawPayload['order_id'])
            : null;
        $transactionStatus = isset($rawPayload['transaction_status']) && is_string($rawPayload['transaction_status'])
            ? strtolower(trim($rawPayload['transaction_status']))
            : null;

        try {
            $subscription = $this->webhookService->handle($rawPayload);

            $this->recordWebhookLog(
                orderId: $orderId !== '' ? $orderId : $subscription->order_number,
                transactionStatus: $transactionStatus,
                httpStatus: 200,
                signatureValid: true,
                processedStatus: 'processed',
                errorMessage: null,
                payload: $sanitizedPayload,
            );

            return response()->json([
                'status' => 'ok',
                'order_number' => $subscription->order_number,
                'subscription_status' => $subscription->status->value,
            ]);
        } catch (InvalidMidtransSignatureException $exception) {
            $this->recordWebhookLog(
                orderId: $orderId !== '' ? $orderId : null,
                transactionStatus: $transactionStatus,
                httpStatus: 403,
                signatureValid: false,
                processedStatus: 'failed',
                errorMessage: $exception->getMessage(),
                payload: $sanitizedPayload,
            );

            return response()->json(['message' => $exception->getMessage()], 403);
        } catch (InvalidArgumentException $exception) {
            $this->recordWebhookLog(
                orderId: $orderId !== '' ? $orderId : null,
                transactionStatus: $transactionStatus,
                httpStatus: 422,
                signatureValid: false,
                processedStatus: 'failed',
                errorMessage: $exception->getMessage(),
                payload: $sanitizedPayload,
            );

            return response()->json(['message' => $exception->getMessage()], 422);
        } catch (DomainException $exception) {
            $this->recordWebhookLog(
                orderId: $orderId !== '' ? $orderId : null,
                transactionStatus: $transactionStatus,
                httpStatus: 404,
                signatureValid: true,
                processedStatus: 'ignored',
                errorMessage: $exception->getMessage(),
                payload: $sanitizedPayload,
            );

            return response()->json(['message' => $exception->getMessage()], 404);
        } catch (Throwable $exception) {
            $this->recordWebhookLog(
                orderId: $orderId !== '' ? $orderId : null,
                transactionStatus: $transactionStatus,
                httpStatus: 500,
                signatureValid: false,
                processedStatus: 'failed',
                errorMessage: $exception->getMessage(),
                payload: $sanitizedPayload,
            );

            return response()->json(['message' => 'Internal webhook processing error.'], 500);
        }
    }

    /**
     * Persist a sanitized webhook log record in platform_webhook_logs when the table exists.
     *
     * @param  array<string, mixed>  $payload
     */
    private function recordWebhookLog(
        ?string $orderId,
        ?string $transactionStatus,
        int $httpStatus,
        bool $signatureValid,
        string $processedStatus,
        ?string $errorMessage,
        array $payload,
    ): void {
        if (! Schema::hasTable('platform_webhook_logs')) {
            return;
        }

        PlatformWebhookLog::query()->create([
            'gateway' => 'midtrans',
            'order_id' => $orderId,
            'transaction_status' => $transactionStatus,
            'http_status' => $httpStatus,
            'signature_valid' => $signatureValid,
            'processed_status' => $processedStatus,
            'error_message' => $errorMessage,
            'payload' => $payload,
            'received_at' => now(),
        ]);
    }

    /**
     * Recursively remove sensitive credential keys so server_key is never persisted to platform_webhook_logs.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sanitizePayload(array $payload): array
    {
        $clean = [];

        foreach ($payload as $key => $value) {
            $normalizedKey = strtolower((string) $key);

            if (in_array($normalizedKey, self::FORBIDDEN_PAYLOAD_KEYS, true)) {
                continue;
            }

            if (is_array($value)) {
                $clean[$key] = $this->sanitizePayload($value);
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
