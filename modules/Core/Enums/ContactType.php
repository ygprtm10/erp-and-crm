<?php

declare(strict_types=1);

namespace Modules\Core\Enums;

/**
 * Classifies CRM contacts as Customer, Supplier/Vendor, or Both for Sales and Purchasing workflows.
 */
enum ContactType: string
{
    case Customer = 'customer';
    case Supplier = 'supplier';
    case Both = 'both';

    /**
     * Return a human-readable Indonesian label for forms, filters, and table badges.
     */
    public function label(): string
    {
        return match ($this) {
            self::Customer => 'Pelanggan',
            self::Supplier => 'Supplier / Vendor',
            self::Both => 'Pelanggan & Supplier',
        };
    }

    /**
     * Map contact type enum cases to Filament 5 semantic badge colors.
     */
    public function color(): string
    {
        return match ($this) {
            self::Customer => 'info',
            self::Supplier => 'warning',
            self::Both => 'success',
        };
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

