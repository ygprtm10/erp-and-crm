<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\SalesReturnResource\Pages;

use Filament\Resources\Pages\ViewRecord;
use Modules\Transaction\Filament\Resources\SalesReturnResource;

/**
 * Displays read-only details and line items of a posted Sales Return.
 */
class ViewSalesReturn extends ViewRecord
{
    /**
     * The parent Filament resource class.
     */
    protected static string $resource = SalesReturnResource::class;
}

