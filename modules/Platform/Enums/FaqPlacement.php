<?php

declare(strict_types=1);

namespace Modules\Platform\Enums;

/**
 * Defines where a CMS FAQ item is displayed across public pages.
 */
enum FaqPlacement: string
{
    case Landing = 'landing';
    case Pricing = 'pricing';
    case Both = 'both';

    /**
     * Return a human-readable Indonesian label for Backoffice UI.
     */
    public function label(): string
    {
        return match ($this) {
            self::Landing => 'Landing Page',
            self::Pricing => 'Halaman Harga',
            self::Both => 'Keduanya',
        };
    }

    /**
     * Return Filament badge color for this placement.
     */
    public function color(): string
    {
        return match ($this) {
            self::Landing => 'info',
            self::Pricing => 'warning',
            self::Both => 'success',
        };
    }

    /**
     * Return key-value options for Filament forms and filters.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::Landing->value => self::Landing->label(),
            self::Pricing->value => self::Pricing->label(),
            self::Both->value => self::Both->label(),
        ];
    }
}

