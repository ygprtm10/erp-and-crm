<?php

declare(strict_types=1);

namespace Modules\Transaction\Enums;

/**
 * Defines lifecycle fulfilment statuses for a sales invoice or POS order.
 */
enum OrderStatus: string
{
    case Draft = 'draft';
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
