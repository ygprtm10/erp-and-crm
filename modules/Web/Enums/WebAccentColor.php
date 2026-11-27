<?php

declare(strict_types=1);

namespace Modules\Web\Enums;

/**
 * Defines curated neutral and brand-safe accent colors for tenant public storefronts.
 */
enum WebAccentColor: string
{
    case Slate = 'slate';
    case Emerald = 'emerald';
    case Blue = 'blue';
    case Amber = 'amber';
    case Rose = 'rose';
    case Indigo = 'indigo';
    case Teal = 'teal';

    /**
     * Return a human-readable Indonesian label for admin settings forms.
     */
    public function label(): string
    {
        return match ($this) {
            self::Slate => 'Slate (Netral)',
            self::Emerald => 'Emerald (Hijau)',
            self::Blue => 'Blue (Biru)',
            self::Amber => 'Amber (Kuning Hangat)',
            self::Rose => 'Rose (Merah Muda)',
            self::Indigo => 'Indigo (Biru Tua)',
            self::Teal => 'Teal (Toska)',
        };
    }
}

