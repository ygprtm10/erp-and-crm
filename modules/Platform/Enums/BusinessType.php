<?php

declare(strict_types=1);

namespace Modules\Platform\Enums;

/**
 * Classifies a tenant company's primary industry profile for context-aware UI adaptation.
 */
enum BusinessType: string
{
    case Retail = 'retail';
    case Fnb = 'fnb';
    case Laundry = 'laundry';
    case Kost = 'kost';
    case Gym = 'gym';
    case Bimbel = 'bimbel';
    case Service = 'service';
    case Office = 'office';
    case Hybrid = 'hybrid';

    /**
     * Return a human-readable Indonesian industry label for UI display.
     */
    public function label(): string
    {
        return match ($this) {
            self::Retail => 'Retail / Toko',
            self::Fnb => 'F&B / Kafe',
            self::Laundry => 'Laundry',
            self::Kost => 'Kost / Hunian',
            self::Gym => 'Gym / Fitness',
            self::Bimbel => 'Bimbel / Kursus',
            self::Service => 'Jasa & Servis',
            self::Office => 'Perkantoran / HRIS',
            self::Hybrid => 'Hybrid / Multi-Usaha',
        };
    }

    /**
     * Map the industry profile to a semantic Filament badge color.
     */
    public function color(): string
    {
        return match ($this) {
            self::Retail => 'primary',
            self::Fnb => 'warning',
            self::Laundry => 'info',
            self::Kost => 'success',
            self::Gym => 'danger',
            self::Bimbel => 'info',
            self::Service => 'warning',
            self::Office => 'gray',
            self::Hybrid => 'primary',
        };
    }

    /**
     * Return value-to-label options suitable for Filament select fields and table filters.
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

    /**
     * Return all backed string values supported by this enum.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $case): string => $case->value,
            self::cases(),
        );
    }
}

