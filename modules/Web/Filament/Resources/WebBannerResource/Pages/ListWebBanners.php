<?php

declare(strict_types=1);

namespace Modules\Web\Filament\Resources\WebBannerResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Web\Filament\Resources\WebBannerResource;

/**
 * List page for tenant storefront banners.
 */
class ListWebBanners extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = WebBannerResource::class;

    /**
     * Register the create banner header action.
     *
     * @return array<int, \Filament\Actions\Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Tambah Banner'),
        ];
    }
}

