<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\PlatformAuditLogResource\Pages;

use Filament\Resources\Pages\ListRecords;
use Modules\Platform\Filament\Admin\Resources\PlatformAuditLogResource;

/**
 * Lists immutable Super Admin audit trail records in /backoffice.
 */
class ListPlatformAuditLogs extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = PlatformAuditLogResource::class;
}
