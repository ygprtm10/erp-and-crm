<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\ClientLogoResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Platform\Filament\Admin\Resources\ClientLogoResource;

/**
 * Edit page for updating a client logo.
 */
class EditClientLogo extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = ClientLogoResource::class;

    /**
     * Provide header actions for EditClientLogo.
     *
     * @return array<int, DeleteAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}

