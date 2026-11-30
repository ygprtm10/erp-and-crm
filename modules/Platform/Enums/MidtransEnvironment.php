<?php

declare(strict_types=1);

namespace Modules\Platform\Enums;

/**
 * Defines Midtrans API runtime environments for the Platform payment gateway.
 */
enum MidtransEnvironment: string
{
    case Sandbox = 'sandbox';
    case Production = 'production';

    /**
     * Return a human-readable environment label.
     */
    public function label(): string
    {
        return match ($this) {
            self::Sandbox => 'Sandbox',
            self::Production => 'Production',
        };
    }

    /**
     * Determine whether this environment targets Midtrans production endpoints.
     */
    public function isProduction(): bool
    {
        return $this === self::Production;
    }
}

