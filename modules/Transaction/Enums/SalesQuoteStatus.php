<?php

declare(strict_types=1);

namespace Modules\Transaction\Enums;

/**
 * Defines lifecycle statuses for Sales Quotations prior to or after conversion into a sales invoice.
 */
enum SalesQuoteStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Accepted = 'accepted';
    case Converted = 'converted';
    case Rejected = 'rejected';
    case Expired = 'expired';

    /**
     * Return a human-readable Indonesian label for UI tables, forms, and badges.
     */
    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Sent => 'Terkirim',
            self::Accepted => 'Disetujui',
            self::Converted => 'Dikonversi',
            self::Rejected => 'Ditolak',
            self::Expired => 'Kedaluwarsa',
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
            self::Accepted => 'primary',
            self::Converted => 'success',
            self::Rejected => 'danger',
            self::Expired => 'warning',
        };
    }

    /**
     * Determine whether a quotation in this status is eligible for conversion into a sales invoice.
     */
    public function canConvert(): bool
    {
        return in_array($this, [self::Draft, self::Sent, self::Accepted], true);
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

