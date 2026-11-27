<?php

declare(strict_types=1);

namespace Modules\Membership\Filament\Resources\MemberCheckInResource\Pages;

use Filament\Resources\Pages\ListRecords;
use Modules\Membership\Filament\Resources\MemberCheckInResource;

/**
 * Lists member check-in and check-out history for the active tenant company.
 */
class ListMemberCheckIns extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = MemberCheckInResource::class;
}

