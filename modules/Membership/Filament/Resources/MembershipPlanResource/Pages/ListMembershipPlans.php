<?php

declare(strict_types=1);

namespace Modules\Membership\Filament\Resources\MembershipPlanResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Membership\Filament\Resources\MembershipPlanResource;

/**
 * Lists membership plans for the active tenant company.
 */
class ListMembershipPlans extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = MembershipPlanResource::class;

    /**
     * Expose the create action in the page header.
     *
     * @return array<int, CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}

