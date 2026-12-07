<?php

declare(strict_types=1);

namespace Modules\Platform\Enums;

/**
 * Defines publication lifecycle states for bilingual SEO blog articles.
 */
enum BlogPostStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Scheduled = 'scheduled';

    /**
     * Return a human-readable Indonesian label for Backoffice forms and badges.
     */
    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Published => 'Terbit',
            self::Scheduled => 'Terjadwal',
        };
    }

    /**
     * Return Filament badge color for this publication status.
     */
    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Published => 'success',
            self::Scheduled => 'warning',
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
            self::Draft->value => self::Draft->label(),
            self::Published->value => self::Published->label(),
            self::Scheduled->value => self::Scheduled->label(),
        ];
    }
}

