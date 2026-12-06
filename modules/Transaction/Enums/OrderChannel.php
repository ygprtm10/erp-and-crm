<?php

declare(strict_types=1);

namespace Modules\Transaction\Enums;

/**
 * Defines supported origination channels for Kledo-aligned sales invoices and POS transactions.
 */
enum OrderChannel: string
{
    case Invoice = 'invoice';
    case Pos = 'pos';
}
