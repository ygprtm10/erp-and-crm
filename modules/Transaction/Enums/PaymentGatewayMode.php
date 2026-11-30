<?php

declare(strict_types=1);

namespace Modules\Transaction\Enums;

/**
 * Defines routing modes for processing customer transaction payments (manual or tenant BYOG Midtrans).
 */
enum PaymentGatewayMode: string
{
    case Manual = 'manual';
    case OwnMidtrans = 'own_midtrans';
}
