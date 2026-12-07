<?php

declare(strict_types=1);

namespace Modules\Platform\Enums;

/**
 * Defines how the Kledo-style social proof business counter is computed.
 */
enum SocialProofCountMode: string
{
    case Manual = 'manual';
    case AutoPlusBase = 'auto_plus_base';

    /**
     * Return a human-readable Indonesian label for Backoffice forms.
     */
    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Angka Manual',
            self::AutoPlusBase => 'Otomatis: Angka Dasar + Jumlah Perusahaan Terdaftar',
        };
    }

    /**
     * Return key-value options suitable for Filament select or radio inputs.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::Manual->value => self::Manual->label(),
            self::AutoPlusBase->value => self::AutoPlusBase->label(),
        ];
    }
}

