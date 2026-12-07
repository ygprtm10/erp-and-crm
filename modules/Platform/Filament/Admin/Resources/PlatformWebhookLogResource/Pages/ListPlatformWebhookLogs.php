<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\PlatformWebhookLogResource\Pages;

use Filament\Resources\Pages\ListRecords;
use Modules\Platform\Filament\Admin\Resources\PlatformWebhookLogResource;

/**
 * Lists sanitized Platform Midtrans webhook delivery logs in /backoffice.
 */
class ListPlatformWebhookLogs extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = PlatformWebhookLogResource::class;
}
