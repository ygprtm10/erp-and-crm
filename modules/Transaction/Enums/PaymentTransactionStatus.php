<?php

declare(strict_types=1);

namespace Modules\Transaction\Enums;

/**
 * Defines settlement and verification states for individual payment attempts in trx_payments.
 */
enum PaymentTransactionStatus: string
{
    case Pending = 'pending';
    case WaitingVerification = 'waiting_verification';
    case Paid = 'paid';
    case Rejected = 'rejected';
    case Failed = 'failed';
    case Refunded = 'refunded';
}
