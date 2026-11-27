<?php

declare(strict_types=1);

namespace Modules\Web\Filament\Resources\WebBannerResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Web\Filament\Resources\WebBannerResource;

/**
 * Create page for a tenant storefront banner.
 */
class CreateWebBanner extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = WebBannerResource::class;
}

