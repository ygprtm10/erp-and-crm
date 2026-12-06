<?php

declare(strict_types=1);

namespace Modules\Platform\Enums;

/**
 * Identifies the business trigger responsible for an automated or manual WhatsApp notification.
 */
enum WhatsAppEventType: string
{
    case OrderPaid = 'order_paid';
    case InvoiceDueReminder = 'invoice_due_reminder';
    case ManualTest = 'manual_test';

    /**
     * Return a human-readable Indonesian label for UI badges and filters.
     */
    public function label(): string
    {
        return match ($this) {
            self::OrderPaid => 'Struk / Tagihan Lunas',
            self::InvoiceDueReminder => 'Pengingat Jatuh Tempo',
            self::ManualTest => 'Uji Koneksi Manual',
        };
    }
}
