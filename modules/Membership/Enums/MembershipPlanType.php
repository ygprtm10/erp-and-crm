<?php

declare(strict_types=1);

namespace Modules\Membership\Enums;

/**
 * Defines supported entitlement structures for membership plans.
 */
enum MembershipPlanType: string
{
    case Duration = 'duration';
    case VisitQuota = 'visit_quota';
    case Hybrid = 'hybrid';
}

