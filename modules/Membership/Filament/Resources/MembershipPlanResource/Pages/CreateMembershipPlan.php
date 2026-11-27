<?php

declare(strict_types=1);

namespace Modules\Membership\Filament\Resources\MembershipPlanResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Membership\Filament\Resources\MembershipPlanResource;

/**
 * Creates a new tenant membership plan record.
 */
class CreateMembershipPlan extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = MembershipPlanResource::class;
}

