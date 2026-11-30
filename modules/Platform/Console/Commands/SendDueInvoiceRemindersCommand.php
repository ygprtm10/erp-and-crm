<?php

declare(strict_types=1);

namespace Modules\Platform\Console\Commands;

use App\Models\Company;
use Illuminate\Console\Command;
use Modules\Platform\Enums\WhatsAppEventType;
use Modules\Platform\Services\FonnteWhatsAppService;
use Modules\Transaction\Enums\OrderStatus;
use Modules\Transaction\Enums\PaymentStatus;
use Modules\Transaction\Models\Order;

/**
 * Queues idempotent WhatsApp due-date reminders for unpaid/partial invoices due today or tomorrow.
 */
class SendDueInvoiceRemindersCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'notifications:send-due-reminders {--company_id= : Optional tenant company ID filter}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Queue WhatsApp payment reminders for unpaid/partial orders due today or tomorrow.';

    /**
     * Execute the console command.
     */
    public function handle(FonnteWhatsAppService $whatsAppService): int
    {
        $rawCompanyId = $this->option('company_id');
        $companyId = $rawCompanyId !== null && $rawCompanyId !== '' ? (int) $rawCompanyId : null;

        $today = now();
        $cutoffDate = now()->addDay()->toDateString();

        $orders = Order::query()
            ->withoutGlobalScope('company')
            ->whereIn('payment_status', [
                PaymentStatus::Unpaid->value,
                PaymentStatus::Partial->value,
            ])
            ->where('order_status', '!=', OrderStatus::Cancelled->value)
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<=', $cutoffDate)
            ->when($companyId !== null, static fn ($query) => $query->where('company_id', $companyId))
            ->with([
                'company',
                'contact' => static fn ($query) => $query->withoutGlobalScope('company'),
            ])
            ->orderBy('due_date')
            ->get();

        $queuedCount = 0;

        foreach ($orders as $order) {
            if (! $order->company instanceof Company) {
                continue;
            }

            $phone = trim((string) ($order->contact?->phone ?? ''));

            if ($phone === '' || ! $whatsAppService->hasFonnteToken($order->company)) {
                continue;
            }

            /** Enforce daily idempotency per order so repeated command runs never double-remind on the same date. */
            if ($whatsAppService->hasExistingLog(
                companyId: (int) $order->company_id,
                eventType: WhatsAppEventType::InvoiceDueReminder,
                referenceType: Order::class,
                referenceId: (int) $order->getKey(),
                onDate: $today,
            )) {
                continue;
            }

            $dueDateLabel = $order->due_date?->format('d M Y') ?? '-';
            $formattedAmount = 'Rp '.number_format((float) $order->grand_total, 0, ',', '.');
            $customerName = $order->contact?->name ?? 'Pelanggan';

            $message = implode("\n", [
                "Halo {$customerName}, pengingat tagihan dari *{$order->company->name}*.",
                "No. Invoice/Order: *{$order->order_number}*",
                "Nominal Tagihan: *{$formattedAmount}*",
                "Jatuh Tempo: *{$dueDateLabel}*",
                'Mohon segera melakukan pembayaran. Terima kasih.',
            ]);

            $whatsAppService->queueMessage(
                company: $order->company,
                recipientPhone: $phone,
                message: $message,
                eventType: WhatsAppEventType::InvoiceDueReminder,
                referenceType: Order::class,
                referenceId: (int) $order->getKey(),
            );

            $queuedCount++;
        }

        $this->info("Queued {$queuedCount} invoice due reminder notification(s).");

        return self::SUCCESS;
    }
}

