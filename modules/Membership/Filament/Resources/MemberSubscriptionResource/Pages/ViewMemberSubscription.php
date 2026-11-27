<?php

declare(strict_types=1);

namespace Modules\Membership\Filament\Resources\MemberSubscriptionResource\Pages;

use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Modules\Membership\Filament\Resources\MemberSubscriptionResource;

/**
 * Displays a member subscription's status, QR card, workflow actions, and audit relation managers.
 */
class ViewMemberSubscription extends ViewRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = MemberSubscriptionResource::class;

    /**
     * Expose subscription lifecycle actions in the detail page header.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return MemberSubscriptionResource::getSubscriptionActions();
    }
}

