<?php

declare(strict_types=1);

namespace Modules\Membership\Enums;

/**
 * Defines lifecycle statuses for a member's subscription entitlement.
 */
enum MembershipStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Frozen = 'frozen';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
}

