<?php

declare(strict_types=1);

namespace Modules\Web\Filament\Resources\LaundryStageTemplateResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Web\Filament\Resources\LaundryStageTemplateResource;

/**
 * Edit page for a tenant laundry workflow stage template.
 */
class EditLaundryStageTemplate extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = LaundryStageTemplateResource::class;

    /**
     * Register the delete header action.
     *
     * @return array<int, \Filament\Actions\Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}

