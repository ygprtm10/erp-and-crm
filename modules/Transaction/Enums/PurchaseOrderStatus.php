<?php

declare(strict_types=1);

namespace Modules\Transaction\Enums;

/**
 * Defines lifecycle statuses for non-posting Purchase Orders prior to or after conversion into a Purchase Bill.
 */
enum PurchaseOrderStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Converted = 'converted';
    case Cancelled = 'cancelled';

    /**
     * Return a human-readable Indonesian label for UI tables, forms, and badges.
     */
    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Sent => 'Terkirim',
            self::Converted => 'Dikonversi',
            self::Cancelled => 'Dibatalkan',
        };
    }

    /**
     * Map status enum cases to Filament 5 semantic badge colors.
     */
    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Sent => 'info',
            self::Converted => 'success',
            self::Cancelled => 'danger',
        };
    }

    /**
     * Determine whether this Purchase Order is eligible for conversion into a Purchase Bill.
     */
    public function canConvert(): bool
    {
        return in_array($this, [self::Draft, self::Sent], true);
    }

    /**
     * Return an option map keyed by enum string value for Filament selects and filters.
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

