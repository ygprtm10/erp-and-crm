<?php

declare(strict_types=1);

namespace Modules\Membership\Enums;

/**
 * Defines supported verification methods when recording a member check-in.
 */
enum CheckInMethod: string
{
    case QrScan = 'qr_scan';
    case Manual = 'manual';
}

