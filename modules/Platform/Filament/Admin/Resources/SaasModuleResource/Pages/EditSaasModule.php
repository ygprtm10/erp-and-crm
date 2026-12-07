<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\SaasModuleResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Platform\Filament\Admin\Resources\SaasModuleResource;
use Modules\Platform\Services\PlatformAuditLogService;

/**
 * Handles editing a SaaS add-on module and recording an audit trail entry.
 */
class EditSaasModule extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = SaasModuleResource::class;

    /**
     * Define header actions shown on the edit page.
     *
     * @return array<int, DeleteAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    /**
     * Record a Super Admin audit entry after updating a module.
     */
    protected function afterSave(): void
    {
        app(PlatformAuditLogService::class)->record(
            action: 'module.updated',
            summary: "Memperbarui modul add-on {$this->record->name} ({$this->record->slug})",
            subject: $this->record,
            metadata: [
                'monthly_price' => (string) $this->record->monthly_price,
                'yearly_price' => $this->record->yearly_price,
                'promo_monthly_price' => $this->record->promo_monthly_price,
            ],
        );
    }
}
