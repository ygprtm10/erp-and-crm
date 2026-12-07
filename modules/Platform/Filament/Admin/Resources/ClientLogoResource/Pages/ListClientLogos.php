<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\ClientLogoResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Platform\Filament\Admin\Resources\ClientLogoResource;

/**
 * List page for managed client logos.
 */
class ListClientLogos extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = ClientLogoResource::class;

    /**
     * Provide the header Create action.
     *
     * @return array<int, CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Tambah Logo Klien'),
        ];
    }
}

