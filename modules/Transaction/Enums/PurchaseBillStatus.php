<?php

declare(strict_types=1);

namespace Modules\Transaction\Enums;

/**
 * Defines settlement statuses for Accounts Payable Purchase Bills.
 */
enum PurchaseBillStatus: string
{
    case Unpaid = 'unpaid';
    case Partial = 'partial';
    case Paid = 'paid';
    case Cancelled = 'cancelled';

    /**
     * Return a human-readable Indonesian label for UI tables, forms, and badges.
     */
    public function label(): string
    {
        return match ($this) {
            self::Unpaid => 'Belum Dibayar',
            self::Partial => 'Dibayar Sebagian',
            self::Paid => 'Lunas',
            self::Cancelled => 'Dibatalkan',
        };
    }

    /**
     * Map status enum cases to Filament 5 semantic badge colors.
     */
    public function color(): string
    {
        return match ($this) {
            self::Unpaid => 'danger',
            self::Partial => 'warning',
            self::Paid => 'success',
            self::Cancelled => 'gray',
        };
    }

    /**
     * Return an option map keyed by enum string value for Filament filters.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}

