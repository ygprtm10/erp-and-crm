<?php

declare(strict_types=1);

namespace Modules\Web\Filament\Resources\WebBannerResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Web\Filament\Resources\WebBannerResource;

/**
 * Edit page for a tenant storefront banner.
 */
class EditWebBanner extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = WebBannerResource::class;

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

