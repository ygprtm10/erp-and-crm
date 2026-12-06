<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\PurchaseReturnResource\Pages;

use Filament\Resources\Pages\ViewRecord;
use Modules\Transaction\Filament\Resources\PurchaseReturnResource;

/**
 * Displays read-only details and line items of a posted Purchase Return.
 */
class ViewPurchaseReturn extends ViewRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = PurchaseReturnResource::class;
}

