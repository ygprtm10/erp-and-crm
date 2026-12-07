<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\SaasBundleResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Platform\Filament\Admin\Resources\SaasBundleResource;
use Modules\Platform\Services\PlatformAuditLogService;

/**
 * Handles editing a SaaS bundle and recording an audit trail entry.
 */
class EditSaasBundle extends EditRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = SaasBundleResource::class;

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
     * Record a Super Admin audit entry after updating a bundle.
     */
    protected function afterSave(): void
    {
        app(PlatformAuditLogService::class)->record(
            action: 'bundle.updated',
            summary: "Memperbarui paket langganan {$this->record->name} ({$this->record->slug})",
            subject: $this->record,
            metadata: [
                'monthly_price' => (string) $this->record->monthly_price,
                'yearly_price' => (string) $this->record->yearly_price,
                'promo_monthly_price' => $this->record->promo_monthly_price,
                'promo_yearly_price' => $this->record->promo_yearly_price,
                'is_active' => (bool) $this->record->is_active,
            ],
        );
    }
}
