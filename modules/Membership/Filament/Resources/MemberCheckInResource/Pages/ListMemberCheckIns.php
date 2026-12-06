<?php

declare(strict_types=1);

namespace Modules\Membership\Filament\Resources\MemberCheckInResource\Pages;

use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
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

    /**
     * Resolve the context-aware listing page title from the parent resource.
     */
    public function getTitle(): string|Htmlable
    {
        return MemberCheckInResource::getNavigationLabel();
    }
}

