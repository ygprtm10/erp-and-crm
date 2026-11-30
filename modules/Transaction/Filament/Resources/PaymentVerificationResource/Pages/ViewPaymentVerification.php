<?php

declare(strict_types=1);

namespace Modules\Transaction\Filament\Resources\PaymentVerificationResource\Pages;

use Filament\Resources\Pages\ViewRecord;
use Modules\Transaction\Filament\Resources\PaymentVerificationResource;

/**
 * Displays detailed manual payment proof information with approve and reject actions.
 */
class ViewPaymentVerification extends ViewRecord
{
    /**
     * Bind the resource class managing this view page.
     */
    protected static string $resource = PaymentVerificationResource::class;

    /**
     * Expose approve and reject verification actions in the page header.
     *
     * @return array<int, \Filament\Actions\Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            PaymentVerificationResource::makeApprovePaymentAction(),
            PaymentVerificationResource::makeRejectPaymentAction(),
        ];
    }
}

