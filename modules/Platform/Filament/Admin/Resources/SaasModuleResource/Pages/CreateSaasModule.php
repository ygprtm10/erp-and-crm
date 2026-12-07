<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\SaasModuleResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Platform\Filament\Admin\Resources\SaasModuleResource;
use Modules\Platform\Services\PlatformAuditLogService;

/**
 * Handles creating a new SaaS add-on module and recording an audit trail entry.
 */
class CreateSaasModule extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = SaasModuleResource::class;

    /**
     * Record a Super Admin audit entry after creating a module.
     */
    protected function afterCreate(): void
    {
        app(PlatformAuditLogService::class)->record(
            action: 'module.created',
            summary: "Membuat modul add-on {$this->record->name} ({$this->record->slug})",
            subject: $this->record,
            metadata: [
                'monthly_price' => (string) $this->record->monthly_price,
                'yearly_price' => $this->record->yearly_price,
            ],
        );
    }
}
