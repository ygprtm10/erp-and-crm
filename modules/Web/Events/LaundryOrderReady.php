<?php

declare(strict_types=1);

namespace Modules\Web\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Transaction\Models\Order;
use Modules\Transaction\Models\OrderStage;

/**
 * Dispatched when a laundry order transitions onto its final ready-for-pickup stage.
 */
class LaundryOrderReady
{
    use Dispatchable;
    use SerializesModels;

    /**
     * Create a new LaundryOrderReady domain event instance.
     */
    public function __construct(
        public readonly Order $order,
        public readonly OrderStage $stage,
    ) {}
}

