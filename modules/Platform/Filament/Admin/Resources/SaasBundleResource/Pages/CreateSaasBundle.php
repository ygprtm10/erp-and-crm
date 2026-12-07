<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\SaasBundleResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Platform\Filament\Admin\Resources\SaasBundleResource;
use Modules\Platform\Services\PlatformAuditLogService;

/**
 * Handles creating a new SaaS bundle and recording an audit trail entry.
 */
class CreateSaasBundle extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = SaasBundleResource::class;

    /**
     * Record a Super Admin audit entry after creating a bundle.
     */
    protected function afterCreate(): void
    {
        app(PlatformAuditLogService::class)->record(
            action: 'bundle.created',
            summary: "Membuat paket langganan {$this->record->name} ({$this->record->slug})",
            subject: $this->record,
            metadata: [
                'monthly_price' => (string) $this->record->monthly_price,
                'yearly_price' => (string) $this->record->yearly_price,
                'is_active' => (bool) $this->record->is_active,
            ],
        );
    }
}
