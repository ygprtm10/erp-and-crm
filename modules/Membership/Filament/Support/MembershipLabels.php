<?php

declare(strict_types=1);

namespace Modules\Membership\Filament\Support;

use Modules\Membership\Enums\CheckInMethod;
use Modules\Membership\Enums\MembershipPlanType;
use Modules\Membership\Enums\MembershipStatus;

/**
 * Centralizes UI labels, semantic Filament badge colors, and Rupiah formatting for Membership components.
 */
final class MembershipLabels
{
    /**
     * Return Indonesian select options for membership plan types.
     *
     * @return array<string, string>
     */
    public static function planTypeOptions(): array
    {
        return collect(MembershipPlanType::cases())
            ->mapWithKeys(static fn (MembershipPlanType $type): array => [$type->value => self::planTypeLabel($type)])
            ->all();
    }

    /**
     * Format a membership plan type for display.
     */
    public static function planTypeLabel(MembershipPlanType $type): string
    {
        return match ($type) {
            MembershipPlanType::Duration => 'Durasi Hari',
            MembershipPlanType::VisitQuota => 'Kuota Kunjungan',
            MembershipPlanType::Hybrid => 'Hybrid (Durasi + Kuota)',
        };
    }

    /**
     * Map a membership plan type to a semantic Filament badge color.
     */
    public static function planTypeColor(MembershipPlanType $type): string
    {
        return match ($type) {
            MembershipPlanType::Duration => 'info',
            MembershipPlanType::VisitQuota => 'warning',
            MembershipPlanType::Hybrid => 'success',
        };
    }

    /**
     * Return Indonesian select options for membership subscription statuses.
     *
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return collect(MembershipStatus::cases())
            ->mapWithKeys(static fn (MembershipStatus $status): array => [$status->value => self::statusLabel($status)])
            ->all();
    }

    /**
     * Format a membership subscription status for display.
     */
    public static function statusLabel(MembershipStatus $status): string
    {
        return match ($status) {
            MembershipStatus::Pending => 'Menunggu',
            MembershipStatus::Active => 'Aktif',
            MembershipStatus::Frozen => 'Freeze (Cuti)',
            MembershipStatus::Expired => 'Kedaluwarsa',
            MembershipStatus::Cancelled => 'Dibatalkan',
        };
    }

    /**
     * Map a membership subscription status to a semantic Filament badge color.
     */
    public static function statusColor(MembershipStatus $status): string
    {
        return match ($status) {
            MembershipStatus::Pending => 'gray',
            MembershipStatus::Active => 'success',
            MembershipStatus::Frozen => 'info',
            MembershipStatus::Expired => 'warning',
            MembershipStatus::Cancelled => 'danger',
        };
    }

    /**
     * Return Indonesian select options for check-in verification methods.
     *
     * @return array<string, string>
     */
    public static function checkInMethodOptions(): array
    {
        return collect(CheckInMethod::cases())
            ->mapWithKeys(static fn (CheckInMethod $method): array => [$method->value => self::checkInMethodLabel($method)])
            ->all();
    }

    /**
     * Format a check-in method for display.
     */
    public static function checkInMethodLabel(CheckInMethod $method): string
    {
        return match ($method) {
            CheckInMethod::QrScan => 'Scan QR',
            CheckInMethod::Manual => 'Manual Frontdesk',
        };
    }

    /**
     * Map a check-in method to a semantic Filament badge color.
     */
    public static function checkInMethodColor(CheckInMethod $method): string
    {
        return match ($method) {
            CheckInMethod::QrScan => 'success',
            CheckInMethod::Manual => 'info',
        };
    }

    /**
     * Format a bcmath decimal string as Indonesian Rupiah without floating-point precision loss.
     */
    public static function formatRupiah(string $amount): string
    {
        $rounded = bcadd($amount, '0', 0);
        $isNegative = str_starts_with($rounded, '-');
        $digits = $isNegative ? substr($rounded, 1) : $rounded;
        $formattedDigits = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $digits);

        return ($isNegative ? '-Rp ' : 'Rp ').$formattedDigits;
    }
}

