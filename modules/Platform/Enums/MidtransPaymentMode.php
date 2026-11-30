<?php

declare(strict_types=1);

namespace Modules\Platform\Enums;

/**
 * Defines the active Midtrans payment engine mode selected for a checkout or payment record.
 */
enum MidtransPaymentMode: string
{
    case Snap = 'snap';
    case CoreApi = 'core_api';

    /**
     * Return a human-readable payment mode label.
     */
    public function label(): string
    {
        return match ($this) {
            self::Snap => 'Midtrans Snap',
            self::CoreApi => 'Midtrans Core API',
        };
    }
}

