<?php

declare(strict_types=1);

namespace Modules\Platform\Listeners;

use App\Models\Company;
use Modules\Platform\Enums\WhatsAppEventType;
use Modules\Platform\Services\FonnteWhatsAppService;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Models\Order;
use Modules\Web\Events\LaundryOrderReady;

/**
 * Queues a WhatsApp pickup notice via Fonnte when a laundry order reaches its final stage.
 */
class SendLaundryReadyWhatsAppListener
{
    /**
     * Inject FonnteWhatsAppService for token check, idempotency, and queued delivery.
     */
    public function __construct(
        private readonly FonnteWhatsAppService $whatsAppService,
    ) {}

    /**
     * Handle the LaundryOrderReady event idempotently.
     */
    public function handle(LaundryOrderReady $event): void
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
            eventType: WhatsAppEventType::LaundryReady,
            referenceType: Order::class,
            referenceId: (int) $order->getKey(),
        )) {
            return;
        }

        $rackLocation = trim((string) ($order->rack_location ?? '')) !== '' ? $order->rack_location : '-';
        $paymentLabel = $order->payment_status === PaymentStatus::Paid ? 'Lunas' : 'Belum Lunas';
        $trackUrl = route('web.laundry.track', [
            'company' => $order->company->slug,
            'orderNumber' => $order->order_number,
        ]);

        $message = implode("\n", [
            "Halo {$order->contact->name}, cucian Anda di *{$order->company->name}* sudah siap diambil.",
            "No. Nota: *{$order->order_number}*",
            "Lokasi Rak: *{$rackLocation}*",
            "Status Pembayaran: *{$paymentLabel}*",
            "Cek detail nota: {$trackUrl}",
        ]);

        $this->whatsAppService->queueMessage(
            company: $order->company,
            recipientPhone: $phone,
            message: $message,
            eventType: WhatsAppEventType::LaundryReady,
            referenceType: Order::class,
            referenceId: (int) $order->getKey(),
        );
    }
}

