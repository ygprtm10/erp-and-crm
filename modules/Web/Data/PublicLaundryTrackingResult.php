<?php

declare(strict_types=1);

namespace Modules\Web\Data;

use Carbon\CarbonInterface;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentStatus;

/**
 * Privacy-safe public laundry tracking DTO omitting customer PII such as phone, email, and address.
 */
readonly class PublicLaundryTrackingResult
{
    /**
     * Construct a public laundry tracking summary.
     *
     * @param  list<array{stage_name: string, started_at: ?CarbonInterface, completed_at: ?CarbonInterface, notes: ?string}>  $stages
     */
    public function __construct(
        public string $orderNumber,
        public string $companyName,
        public string $companySlug,
        public OrderStatus $orderStatus,
        public PaymentStatus $paymentStatus,
        public string $grandTotal,
        public ?CarbonInterface $estimatedReadyAt,
        public ?string $rackLocation,
        public ?CarbonInterface $pickedUpAt,
        public ?string $currentStageName,
        public array $stages,
    ) {}
}

