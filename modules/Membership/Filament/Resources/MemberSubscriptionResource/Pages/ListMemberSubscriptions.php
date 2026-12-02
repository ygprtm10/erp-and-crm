<?php

declare(strict_types=1);

namespace Modules\Membership\Filament\Resources\MemberSubscriptionResource\Pages;

use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Modules\Membership\Filament\Resources\MemberSubscriptionResource;

/**
 * Lists member subscriptions and exposes the service-backed enrollment/renewal header action.
 */
class ListMemberSubscriptions extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = MemberSubscriptionResource::class;

    /**
     * Expose member enrollment and renewal action in the listing header.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            MemberSubscriptionResource::getRegisterNewMemberAction(),
            MemberSubscriptionResource::getGenerateDueRenewalsAction(),
            MemberSubscriptionResource::getRegisterOrRenewAction(),
        ];
    }
}

