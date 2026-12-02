<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\CompanyResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Platform\Filament\Admin\Resources\CompanyResource;

/**
 * Handles editing of an existing tenant Company record.
 */
class EditCompany extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = CompanyResource::class;

    /**
     * Define header actions shown on the edit page.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            CompanyResource::makeManageModulesAction(),
            CompanyResource::makeApplyBundleAction(),
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }
}
