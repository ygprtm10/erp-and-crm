<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Tenant\Resources\WhatsAppLogResource\Pages;

use Filament\Resources\Pages\ListRecords;
use Modules\Platform\Filament\Tenant\Resources\WhatsAppLogResource;

/**
 * Lists tenant-scoped WhatsApp notification logs.
 */
class ListWhatsAppLogs extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = WhatsAppLogResource::class;
}

