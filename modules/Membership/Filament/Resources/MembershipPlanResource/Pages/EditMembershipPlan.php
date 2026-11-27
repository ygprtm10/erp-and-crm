<?php

declare(strict_types=1);

namespace Modules\Membership\Filament\Resources\MembershipPlanResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Membership\Filament\Resources\MembershipPlanResource;
use Modules\Membership\Models\MembershipPlan;

/**
 * Edits an existing tenant membership plan record.
 */
class EditMembershipPlan extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = MembershipPlanResource::class;

    /**
     * Expose delete action in header only when the plan has no linked subscriptions.
     *
     * @return array<int, DeleteAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->visible(static fn (MembershipPlan $record): bool => ! $record->subscriptions()->exists()),
        ];
    }
}

