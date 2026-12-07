<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\PlatformAuditLogResource\Pages;

use Filament\Resources\Pages\ViewRecord;
use Modules\Platform\Filament\Admin\Resources\PlatformAuditLogResource;

/**
 * Displays a single immutable Super Admin audit log record in /backoffice.
 */
class ViewPlatformAuditLog extends ViewRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = PlatformAuditLogResource::class;
}
