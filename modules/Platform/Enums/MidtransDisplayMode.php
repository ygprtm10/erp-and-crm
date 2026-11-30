<?php

declare(strict_types=1);

namespace Modules\Platform\Enums;

/**
 * Defines which Midtrans payment integration modes are exposed to tenants and customers.
 */
enum MidtransDisplayMode: string
{
    case Snap = 'snap';
    case CoreApi = 'core_api';
    case Both = 'both';

    /**
     * Return a human-readable display mode label.
     */
    public function label(): string
    {
        return match ($this) {
            self::Snap => 'Midtrans Snap Only',
            self::CoreApi => 'Midtrans Core API Only',
            self::Both => 'Snap & Core API',
        };
    }

    /**
     * Determine whether Midtrans Snap checkout is allowed under this display mode.
     */
    public function allowsSnap(): bool
    {
        return in_array($this, [self::Snap, self::Both], true);
    }

    /**
     * Determine whether Midtrans Core API checkout is allowed under this display mode.
     */
    public function allowsCoreApi(): bool
    {
        return in_array($this, [self::CoreApi, self::Both], true);
    }
}

