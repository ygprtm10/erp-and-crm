<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\PaymentVerificationResource\Pages;

use Filament\Resources\Pages\ListRecords;
use Modules\Transaction\Filament\Resources\PaymentVerificationResource;

/**
 * Displays the tenant manual payment proof verification queue table.
 */
class ListPaymentVerifications extends ListRecords
{
    /**
     * Bind the resource class managing this listing page.
     */
    protected static string $resource = PaymentVerificationResource::class;
}

