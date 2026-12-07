<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\SaasPromoCodeResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Platform\Filament\Admin\Resources\SaasPromoCodeResource;
use Modules\Platform\Services\PlatformAuditLogService;

/**
 * Handles editing a SaaS promo code and logging the action to platform_audit_logs.
 */
class EditSaasPromoCode extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = SaasPromoCodeResource::class;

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
     * Record a Super Admin audit log entry after updating a promo code.
     */
    protected function afterSave(): void
    {
        app(PlatformAuditLogService::class)->record(
            action: 'promo_code.updated',
            summary: "Memperbarui kode promo {$this->record->code} ({$this->record->name})",
            subject: $this->record,
            metadata: [
                'code' => (string) $this->record->code,
                'is_active' => (bool) $this->record->is_active,
            ],
        );
    }
}
