<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Platform\Exceptions\InvalidMidtransSignatureException;
use Modules\Platform\Services\SaasMidtransWebhookService;

/**
 * Thin HTTP controller delegating SaaS subscription Midtrans webhooks to SaasMidtransWebhookService.
 */
class SaasMidtransWebhookController
{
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
        try {
            $subscription = $this->webhookService->handle($request->all());

            return response()->json([
                'status' => 'ok',
                'order_number' => $subscription->order_number,
                'subscription_status' => $subscription->status->value,
            ]);
        } catch (InvalidMidtransSignatureException $exception) {
            return response()->json(['message' => $exception->getMessage()], 403);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        } catch (DomainException $exception) {
            return response()->json(['message' => $exception->getMessage()], 404);
        }
    }
}

