<?php

declare(strict_types=1);

namespace Modules\Platform\Enums;

/**
 * Defines supported tenant-owned manual payment collection methods for customer payments.
 */
enum ManualPaymentMethodType: string
{
    case BankTransfer = 'bank_transfer';
    case QrisStatic = 'qris_static';

    /**
     * Return a human-readable label for UI display.
     */
    public function label(): string
    {
        return match ($this) {
            self::BankTransfer => 'Transfer Bank',
            self::QrisStatic => 'QRIS Statis',
        };
    }
}

