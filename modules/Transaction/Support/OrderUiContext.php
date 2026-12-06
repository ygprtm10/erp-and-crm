<?php

declare(strict_types=1);

namespace Modules\Transaction\Support;

use App\Models\Company;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentStatus;

/**
 * Resolves uniform Kledo-aligned UI labels, Rupiah formatting, and filter options for sales invoices and POS orders.
 */
class OrderUiContext
{
    /**
     * Determine whether the tenant has the POS module active.
     */
    public static function canUsePos(Company $company): bool
    {
        return $company->hasActiveModule('pos');
    }

    /**
     * Return clean Kledo-aligned order channel options based on whether the tenant uses POS.
     *
     * @return array<string, string>
     */
    public static function getAllowedChannels(Company $company): array
    {
        $channels = [
            OrderChannel::Invoice->value => self::formatChannelLabel(OrderChannel::Invoice),
        ];

        if (self::canUsePos($company)) {
            $channels[OrderChannel::Pos->value] = self::formatChannelLabel(OrderChannel::Pos);
        }

        return $channels;
    }

    /**
     * Return uniform Kledo-aligned order status options.
     *
     * @return array<string, string>
     */
    public static function getAllowedOrderStatuses(?Company $company = null): array
    {
        return [
            OrderStatus::Pending->value => self::formatOrderStatusLabel(OrderStatus::Pending),
            OrderStatus::Processing->value => self::formatOrderStatusLabel(OrderStatus::Processing),
            OrderStatus::Completed->value => self::formatOrderStatusLabel(OrderStatus::Completed),
            OrderStatus::Cancelled->value => self::formatOrderStatusLabel(OrderStatus::Cancelled),
        ];
    }

    /**
     * Return the uniform Kledo sidebar navigation group for sales orders and payment verifications.
     */
    public static function getTransactionNavigationGroup(?Company $company = null): string
    {
        return 'Penjualan';
    }

    /**
     * Return the uniform Kledo sidebar navigation label for sales invoices and orders.
     */
    public static function getNavigationLabel(?Company $company = null): string
    {
        return 'Tagihan Penjualan';
    }

    /**
     * Return all order channel options as a fallback when no tenant context is active.
     *
     * @return array<string, string>
     */
    public static function defaultChannelOptions(): array
    {
        $options = [];

        foreach (OrderChannel::cases() as $channel) {
            $options[$channel->value] = self::formatChannelLabel($channel);
        }

        return $options;
    }

    /**
     * Return all order status options as a fallback when no tenant context is active.
     *
     * @return array<string, string>
     */
    public static function defaultOrderStatusOptions(): array
    {
        $options = [];

        foreach (OrderStatus::cases() as $status) {
            $options[$status->value] = self::formatOrderStatusLabel($status);
        }

        return $options;
    }

    /**
     * Format an OrderChannel enum case into a concise Indonesian label.
     */
    public static function formatChannelLabel(OrderChannel $channel): string
    {
        return match ($channel) {
            OrderChannel::Invoice => 'Tagihan Penjualan',
            OrderChannel::Pos => 'Kasir POS',
        };
    }

    /**
     * Format an OrderStatus enum case into a concise Indonesian label.
     */
    public static function formatOrderStatusLabel(OrderStatus $status): string
    {
        return match ($status) {
            OrderStatus::Draft => 'Draf',
            OrderStatus::Pending => 'Menunggu',
            OrderStatus::Processing => 'Diproses',
            OrderStatus::Completed => 'Selesai',
            OrderStatus::Cancelled => 'Dibatalkan',
        };
    }

    /**
     * Format a PaymentStatus enum case into a concise Indonesian label.
     */
    public static function formatPaymentStatusLabel(PaymentStatus $status): string
    {
        return match ($status) {
            PaymentStatus::Unpaid => 'Belum Lunas',
            PaymentStatus::Partial => 'Sebagian',
            PaymentStatus::Paid => 'Lunas',
            PaymentStatus::Refunded => 'Dikembalikan',
        };
    }

    /**
     * Format a decimal money string into an Indonesian Rupiah display string.
     */
    public static function formatRupiah(string $amount): string
    {
        $isNegative = str_starts_with($amount, '-');
        $absolute = $isNegative ? substr($amount, 1) : $amount;
        $formatted = 'Rp '.number_format((float) $absolute, 0, ',', '.');

        return $isNegative ? '-'.$formatted : $formatted;
    }
}
