<?php

declare(strict_types=1);

namespace Modules\Platform\Enums;

/**
 * Defines which SaaS catalog items a subscription promo code can be applied to.
 */
enum PromoApplicableTarget: string
{
    case All = 'all';
    case Bundle = 'bundle';
    case Module = 'module';

    /**
     * Return a human-readable Indonesian label for Backoffice forms and tables.
     */
    public function label(): string
    {
        return match ($this) {
            self::All => 'Semua (Paket & Modul)',
            self::Bundle => 'Khusus Paket Langganan',
            self::Module => 'Khusus Modul Add-On',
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
            self::All->value => self::All->label(),
            self::Bundle->value => self::Bundle->label(),
            self::Module->value => self::Module->label(),
        ];
    }
}
