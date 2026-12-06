<?php

declare(strict_types=1);

namespace Modules\Transaction\Services;

use App\Models\Company;
use DomainException;
use Modules\Platform\Enums\MidtransCoreChannel;
use Modules\Platform\Enums\MidtransPaymentMode;
use Modules\Platform\Services\PaymentGatewayResolver;
use Modules\Platform\Services\PlatformPaymentSettingService;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\Payment;
use Modules\Transaction\Services\MidtransPaymentGeneratorService;

/**
 * Resolves public tenant-owned BYOG Midtrans UI options and formats payment instructions without exposing server keys.
 */
class PublicOnlinePaymentUiService
{
    /**
     * Inject payment generator, gateway resolver, and URL helper services.
     */
    public function __construct(
        private readonly MidtransPaymentGeneratorService $paymentGenerator,
        private readonly PaymentGatewayResolver $paymentGatewayResolver,
        private readonly PlatformPaymentSettingService $platformPaymentSettingService,
    ) {}

    /**
     * Resolve permitted BYOG Midtrans payment tabs and Core API channels for the given company's public checkout UI.
     *
     * @return array{
     *     allows_snap: bool,
     *     allows_core_api: bool,
     *     default_tab: string,
     *     core_channels: list<array{value: string, label: string, is_va: bool}>
     * }
     */
    public function resolveOptionsForCompany(Company $company): array
    {
        $byogConfig = $this->paymentGatewayResolver->resolveTenantByogConfig($company);

        if (! $byogConfig['is_own_midtrans'] || ! $this->paymentGenerator->isAvailableForCompany($company)) {
            return [
                'allows_snap' => false,
                'allows_core_api' => false,
                'default_tab' => 'snap',
                'core_channels' => [],
            ];
        }

        $enabledSlugs = $byogConfig['enabled_channels'];

        $channels = [];
        foreach (MidtransCoreChannel::cases() as $channel) {
            if (in_array($channel->value, $enabledSlugs, true)) {
                $channels[] = [
                    'value' => $channel->value,
                    'label' => $channel->label(),
                    'is_va' => $channel->isVirtualAccount(),
                ];
            }
        }

        return [
            'allows_snap' => true,
            'allows_core_api' => false,
            'default_tab' => 'snap',
            'core_channels' => $channels,
        ];
    }

    /**
     * Generate an online BYOG Midtrans payment and return sanitized public UI instructions (client_key only).
     *
     * @return array{
     *     gateway_reference: string|null,
     *     payment_mode: string,
     *     payment_channel: string,
     *     channel_label: string,
     *     snap_token: string|null,
     *     snap_js_url: string|null,
     *     snap_client_key: string|null,
     *     payment_url: string|null,
     *     qris_string: string|null,
     *     qris_image_url: string|null,
     *     va_bank: string|null,
     *     va_number: string|null,
     *     expires_at_label: string|null,
     *     expires_at_formatted: string|null,
     *     expires_at_iso: string|null,
     *     is_expired: bool,
     *     payment_status: string
     * }
     */
    public function generateAndFormatInstruction(Order $order, Company $company, string $channelType): array
    {
        $isSnapChannel = $channelType === 'snap' || str_starts_with($channelType, 'snap:') || $channelType === 'gopay';
        $selectedSnapSlug = match (true) {
            str_starts_with($channelType, 'snap:') => substr($channelType, 5),
            $channelType === 'gopay' => MidtransCoreChannel::Gopay->value,
            default => null,
        };

        $payment = match (true) {
            $isSnapChannel => $this->paymentGenerator->generateSnapPayment($order, selectedChannel: $selectedSnapSlug),
            $channelType === 'qris' => $this->paymentGenerator->generateQrisPayment($order),
            default => $this->paymentGenerator->generateVirtualAccountPayment(
                $order,
                MidtransCoreChannel::from($channelType),
            ),
        };

        return $this->formatInstructionForPayment($payment, $order->refresh(), $company);
    }

    /**
     * Format an existing pending or settled BYOG Midtrans Payment record into sanitized public UI instructions.
     *
     * @return array{
     *     payment_id: int,
     *     gateway_reference: string|null,
     *     payment_mode: string,
     *     payment_channel: string,
     *     channel_label: string,
     *     formatted_amount: string,
     *     snap_token: string|null,
     *     snap_js_url: string|null,
     *     snap_client_key: string|null,
     *     payment_url: string|null,
     *     qris_string: string|null,
     *     qris_image_url: string|null,
     *     va_bank: string|null,
     *     va_number: string|null,
     *     expires_at_label: string|null,
     *     expires_at_formatted: string|null,
     *     expires_at_iso: string|null,
     *     is_expired: bool,
     *     payment_status: string
     * }
     */
    public function formatInstructionForPayment(Payment $payment, Order $order, Company $company): array
    {
        $isSnapChannel = $payment->payment_mode === MidtransPaymentMode::Snap || filled($payment->snap_token);
        $channelSlug = (string) ($payment->payment_channel ?? ($isSnapChannel ? 'snap' : 'qris'));

        $snapJsUrl = null;
        $snapClientKey = null;

        try {
            $credentials = $this->paymentGatewayResolver->resolveForCompany($company);
            $snapJsUrl = $this->platformPaymentSettingService->resolveSnapJsUrl($credentials->isProduction);
            $snapClientKey = $credentials->clientKey !== '' ? $credentials->clientKey : null;
        } catch (DomainException) {
            $snapJsUrl = null;
            $snapClientKey = null;
        }

        $paymentMode = $isSnapChannel ? 'snap' : 'core_api';
        $channelEnum = MidtransCoreChannel::tryFrom($channelSlug);
        $channelLabel = $isSnapChannel
            ? ($channelEnum instanceof MidtransCoreChannel ? 'Midtrans Snap • '.$channelEnum->label() : 'Midtrans Snap')
            : ($channelEnum?->label() ?? strtoupper($channelSlug));

        $tenantTimezone = $this->paymentGatewayResolver->resolveTenantTimezone($company);
        $formattedExpiresAt = $this->paymentGatewayResolver->formatDateTimeForCompany($company, $payment->expires_at, '') ?: null;
        $formattedAmount = 'Rp '.number_format((float) $payment->amount, 0, ',', '.');

        return [
            'payment_id' => (int) $payment->getKey(),
            'gateway_reference' => $payment->gateway_reference,
            'payment_mode' => $paymentMode,
            'payment_channel' => $channelSlug,
            'channel_label' => $channelLabel,
            'formatted_amount' => $formattedAmount,
            'snap_token' => $isSnapChannel ? $payment->snap_token : null,
            'snap_js_url' => $isSnapChannel ? $snapJsUrl : null,
            'snap_client_key' => $isSnapChannel ? $snapClientKey : null,
            'payment_url' => $isSnapChannel ? $payment->payment_url : null,
            'qris_string' => $channelSlug === 'qris' && ! $isSnapChannel ? $payment->qris_string : null,
            'qris_image_url' => $channelSlug === 'qris' && ! $isSnapChannel ? ($payment->qris_url ?? $payment->payment_url) : null,
            'va_bank' => $payment->va_bank !== null ? strtoupper($payment->va_bank) : null,
            'va_number' => $payment->va_number,
            'expires_at_label' => $formattedExpiresAt,
            'expires_at_formatted' => $formattedExpiresAt,
            'expires_at_iso' => $payment->expires_at?->copy()->timezone($tenantTimezone)->toIso8601String(),
            'is_expired' => $payment->expires_at !== null && $payment->expires_at->isPast(),
            'payment_status' => $order->payment_status->value,
        ];
    }
}
