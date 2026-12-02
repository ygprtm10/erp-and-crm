<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\CompanyResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Modules\Platform\Filament\Admin\Resources\CompanyResource;

/**
 * Displays tenant Company details alongside module management header actions and relation manager.
 */
class ViewCompany extends ViewRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = CompanyResource::class;

    /**
     * Define header actions shown on the view page.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            CompanyResource::makeManageModulesAction(),
            CompanyResource::makeApplyBundleAction(),
            EditAction::make(),
        ];
    }
}
