<?php

declare(strict_types=1);

namespace Modules\Platform\Enums;

/**
 * Defines delivery states for Fonnte WhatsApp notification audit logs.
 */
enum WhatsAppLogStatus: string
{
    case Queued = 'queued';
    case Sent = 'sent';
    case Failed = 'failed';
    case Skipped = 'skipped';

    /**
     * Return a concise display label for the notification status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Queued => 'Queued',
            self::Sent => 'Sent',
            self::Failed => 'Failed',
            self::Skipped => 'Skipped',
        };
    }

    /**
     * Return the semantic Filament badge color for this notification status.
     */
    public function color(): string
    {
        return match ($this) {
            self::Queued => 'info',
            self::Sent => 'success',
            self::Failed => 'danger',
            self::Skipped => 'warning',
        };
    }
}

