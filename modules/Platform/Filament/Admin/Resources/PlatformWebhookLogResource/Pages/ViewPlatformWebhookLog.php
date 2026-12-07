<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\PlatformWebhookLogResource\Pages;

use Filament\Resources\Pages\ViewRecord;
use Modules\Platform\Filament\Admin\Resources\PlatformWebhookLogResource;

/**
 * Displays a single sanitized Platform Midtrans webhook payload in /backoffice.
 */
class ViewPlatformWebhookLog extends ViewRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = PlatformWebhookLogResource::class;
}
