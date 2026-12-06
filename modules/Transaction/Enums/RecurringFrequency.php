<?php

declare(strict_types=1);

namespace Modules\Transaction\Enums;

/**
 * Defines billing cycle frequencies supported by generic recurring invoice schedules.
 */
enum RecurringFrequency: string
{
    case Daily = 'daily';
    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Yearly = 'yearly';

    /**
     * Return a human-readable Indonesian label for forms, badges, and tables.
     */
    public function label(): string
    {
        return match ($this) {
            self::Daily => 'Harian',
            self::Weekly => 'Mingguan',
            self::Monthly => 'Bulanan',
            self::Quarterly => 'Triwulanan',
            self::Yearly => 'Tahunan',
        };
    }

    /**
     * Return an option map keyed by enum string value for Filament selects.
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

