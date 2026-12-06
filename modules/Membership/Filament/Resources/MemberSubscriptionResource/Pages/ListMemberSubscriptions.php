<?php

declare(strict_types=1);

namespace Modules\Membership\Filament\Resources\MemberSubscriptionResource\Pages;

use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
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
     * Resolve the context-aware listing page title from the parent resource.
     */
    public function getTitle(): string|Htmlable
    {
        return MemberSubscriptionResource::getNavigationLabel();
    }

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

