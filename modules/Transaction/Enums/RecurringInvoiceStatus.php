<?php

declare(strict_types=1);

namespace Modules\Transaction\Enums;

/**
 * Defines operational lifecycle statuses for recurring invoice schedules.
 */
enum RecurringInvoiceStatus: string
{
    case Active = 'active';
    case Paused = 'paused';
    case Completed = 'completed';

    /**
     * Return a human-readable Indonesian label for UI tables and badges.
     */
    public function label(): string
    {
        return match ($this) {
            self::Active => 'Aktif',
            self::Paused => 'Dijeda',
            self::Completed => 'Selesai',
        };
    }

    /**
     * Map status cases to Filament 5 semantic badge colors.
     */
    public function color(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::Paused => 'warning',
            self::Completed => 'gray',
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

