<?php

declare(strict_types=1);

namespace Modules\Platform\Listeners;

use App\Models\Company;
use Modules\Platform\Enums\WhatsAppEventType;
use Modules\Platform\Services\FonnteWhatsAppService;
use Modules\Transaction\Enums\OrderChannel;
use Modules\Transaction\Events\OrderPaid;
use Modules\Transaction\Models\Order;

/**
 * Queues a WhatsApp receipt notification via Fonnte once an order is settled.
 */
class SendOrderPaidWhatsAppListener
{
    /**
     * Inject FonnteWhatsAppService for token check, idempotency, and queued delivery.
     */
    public function __construct(
        private readonly FonnteWhatsAppService $whatsAppService,
    ) {}

    /**
     * Handle the OrderPaid domain event idempotently without blocking checkout responses.
     */
    public function handle(OrderPaid $event): void
    {
        $order = Order::query()
            ->withoutGlobalScope('company')
            ->with([
                'company',
                'contact' => static fn ($query) => $query->withoutGlobalScope('company'),
            ])
            ->find($event->order->getKey());

        if (! $order instanceof Order || ! $order->company instanceof Company) {
            return;
        }

        $phone = trim((string) ($order->contact?->phone ?? ''));

        if ($phone === '' || ! $this->whatsAppService->hasFonnteToken($order->company)) {
            return;
        }

        if ($this->whatsAppService->hasExistingLog(
            companyId: (int) $order->company_id,
            eventType: WhatsAppEventType::OrderPaid,
            referenceType: Order::class,
            referenceId: (int) $order->getKey(),
        )) {
            return;
        }

        $formattedTotal = 'Rp '.number_format((float) $order->grand_total, 0, ',', '.');
        $lines = [
            "Halo {$order->contact->name}, terima kasih telah bertransaksi di *{$order->company->name}*.",
            "No. Order: *{$order->order_number}*",
            "Total Dibayar: *{$formattedTotal}* (Lunas)",
        ];

        if (in_array($order->channel, [OrderChannel::Laundry, OrderChannel::Web], true)) {
            $trackUrl = route('web.laundry.track', [
                'company' => $order->company->slug,
                'orderNumber' => $order->order_number,
            ]);
            $lines[] = "Pantau status pesanan Anda di: {$trackUrl}";
        }

        $this->whatsAppService->queueMessage(
            company: $order->company,
            recipientPhone: $phone,
            message: implode("\n", $lines),
            eventType: WhatsAppEventType::OrderPaid,
            referenceType: Order::class,
            referenceId: (int) $order->getKey(),
        );
    }
}

