<?php

declare(strict_types=1);

namespace Modules\Platform\Enums;

/**
 * Defines whether tenant customer payments are collected manually or directly via tenant-owned Midtrans (BYOG).
 */
enum PaymentGatewayMode: string
{
    case ManualOnly = 'manual_only';
    case OwnMidtrans = 'own_midtrans';

    /**
     * Return a human-readable label for UI display.
     */
    public function label(): string
    {
        return match ($this) {
            self::ManualOnly => 'Manual Saja (Transfer Bank & QRIS Statis)',
            self::OwnMidtrans => 'BYOG — Midtrans Milik Sendiri',
        };
    }
}
