<?php

declare(strict_types=1);

namespace Modules\Web\Filament\Support;

use Modules\Transaction\Enums\KitchenStatus;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Web\Enums\WebAccentColor;

/**
 * Centralizes Indonesian UI labels, Filament badge colors, Rupiah formatting, and static accent classes for Web UI.
 */
final class WebLabels
{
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

    /**
     * Return select options for all WebAccentColor enum values.
     *
     * @return array<string, string>
     */
    public static function accentColorOptions(): array
    {
        $options = [];

        foreach (WebAccentColor::cases() as $color) {
            $options[$color->value] = $color->label();
        }

        return $options;
    }

    /**
     * Return static Tailwind classes for primary accent buttons and badges on public storefronts.
     */
    public static function publicAccentButtonClasses(WebAccentColor $color): string
    {
        return match ($color) {
            WebAccentColor::Slate => 'bg-slate-900 text-white hover:bg-slate-800',
            WebAccentColor::Emerald => 'bg-emerald-700 text-white hover:bg-emerald-800',
            WebAccentColor::Blue => 'bg-blue-700 text-white hover:bg-blue-800',
            WebAccentColor::Amber => 'bg-amber-600 text-white hover:bg-amber-700',
            WebAccentColor::Rose => 'bg-rose-700 text-white hover:bg-rose-800',
            WebAccentColor::Indigo => 'bg-indigo-700 text-white hover:bg-indigo-800',
            WebAccentColor::Teal => 'bg-teal-700 text-white hover:bg-teal-800',
        };
    }

    /**
     * Return static Tailwind classes for subtle accent badges on public storefronts.
     */
    public static function publicAccentBadgeClasses(WebAccentColor $color): string
    {
        return match ($color) {
            WebAccentColor::Slate => 'border-slate-300 bg-slate-100 text-slate-800',
            WebAccentColor::Emerald => 'border-emerald-200 bg-emerald-50 text-emerald-800',
            WebAccentColor::Blue => 'border-blue-200 bg-blue-50 text-blue-800',
            WebAccentColor::Amber => 'border-amber-200 bg-amber-50 text-amber-800',
            WebAccentColor::Rose => 'border-rose-200 bg-rose-50 text-rose-800',
            WebAccentColor::Indigo => 'border-indigo-200 bg-indigo-50 text-indigo-800',
            WebAccentColor::Teal => 'border-teal-200 bg-teal-50 text-teal-800',
        };
    }

    /**
     * Map KitchenStatus enum to a human-readable Indonesian label.
     */
    public static function kitchenStatusLabel(?KitchenStatus $status): string
    {
        return match ($status) {
            KitchenStatus::Queued => 'Antrean',
            KitchenStatus::Cooking => 'Dimasak',
            KitchenStatus::Done => 'Selesai',
            null => '-',
        };
    }

    /**
     * Map KitchenStatus enum to a semantic Filament badge color.
     */
    public static function kitchenStatusColor(?KitchenStatus $status): string
    {
        return match ($status) {
            KitchenStatus::Queued => 'warning',
            KitchenStatus::Cooking => 'info',
            KitchenStatus::Done => 'success',
            null => 'gray',
        };
    }

    /**
     * Map OrderStatus enum to a human-readable Indonesian label.
     */
    public static function orderStatusLabel(OrderStatus $status): string
    {
        return match ($status) {
            OrderStatus::Draft => 'Draf',
            OrderStatus::Pending => 'Menunggu',
            OrderStatus::Processing => 'Diproses',
            OrderStatus::Cooking => 'Diproses',
            OrderStatus::Served => 'Siap / Disajikan',
            OrderStatus::Completed => 'Selesai',
            OrderStatus::Cancelled => 'Dibatalkan',
        };
    }

    /**
     * Map OrderStatus enum to a semantic Filament badge color.
     */
    public static function orderStatusColor(OrderStatus $status): string
    {
        return match ($status) {
            OrderStatus::Draft => 'gray',
            OrderStatus::Pending => 'warning',
            OrderStatus::Processing, OrderStatus::Cooking => 'info',
            OrderStatus::Served => 'primary',
            OrderStatus::Completed => 'success',
            OrderStatus::Cancelled => 'danger',
        };
    }

    /**
     * Map PaymentStatus enum to a human-readable Indonesian label.
     */
    public static function paymentStatusLabel(PaymentStatus $status): string
    {
        return match ($status) {
            PaymentStatus::Unpaid => 'Belum Lunas',
            PaymentStatus::Partial => 'Sebagian (DP)',
            PaymentStatus::Paid => 'Lunas',
            PaymentStatus::Refunded => 'Dikembalikan',
        };
    }

    /**
     * Map PaymentStatus enum to a semantic Filament badge color.
     */
    public static function paymentStatusColor(PaymentStatus $status): string
    {
        return match ($status) {
            PaymentStatus::Unpaid => 'danger',
            PaymentStatus::Partial => 'warning',
            PaymentStatus::Paid => 'success',
            PaymentStatus::Refunded => 'gray',
        };
    }
}

