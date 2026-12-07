<?php

declare(strict_types=1);

namespace Modules\Platform\Filament\Admin\Resources\SaasPromoCodeResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Platform\Filament\Admin\Resources\SaasPromoCodeResource;

/**
 * Lists all SaaS subscription promo codes in /backoffice.
 */
class ListSaasPromoCodes extends ListRecords
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = SaasPromoCodeResource::class;

    /**
     * Define header actions shown above the promo code table.
     *
     * @return array<int, CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Buat Kode Promo'),
        ];
    }
}
