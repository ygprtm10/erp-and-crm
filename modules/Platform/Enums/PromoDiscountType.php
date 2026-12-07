<?php

declare(strict_types=1);

namespace Modules\Platform\Enums;

/**
 * Defines supported discount calculation strategies for SaaS subscription promo codes.
 */
enum PromoDiscountType: string
{
    case Percentage = 'percentage';
    case Fixed = 'fixed';

    /**
     * Return a human-readable Indonesian label for Backoffice forms and tables.
     */
    public function label(): string
    {
        return match ($this) {
            self::Percentage => 'Persentase (%)',
            self::Fixed => 'Potongan Nominal (Rp)',
        };
    }

    /**
     * Return key-value options for Filament select controls.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::Percentage->value => self::Percentage->label(),
            self::Fixed->value => self::Fixed->label(),
        ];
    }
}
