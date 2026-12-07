<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\SaasPromoCodeResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Platform\Filament\Admin\Resources\SaasPromoCodeResource;
use Modules\Platform\Services\PlatformAuditLogService;

/**
 * Handles creating a SaaS promo code and logging the action to platform_audit_logs.
 */
class CreateSaasPromoCode extends CreateRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = SaasPromoCodeResource::class;

    /**
     * Record a Super Admin audit log entry after creating a promo code.
     */
    protected function afterCreate(): void
    {
        app(PlatformAuditLogService::class)->record(
            action: 'promo_code.created',
            summary: "Membuat kode promo {$this->record->code} ({$this->record->name})",
            subject: $this->record,
            metadata: [
                'code' => (string) $this->record->code,
                'discount_type' => $this->record->discount_type->value,
                'discount_value' => (string) $this->record->discount_value,
            ],
        );
    }
}
