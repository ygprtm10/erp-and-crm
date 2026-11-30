<?php

declare(strict_types=1);

namespace Modules\Platform\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Platform\Enums\WhatsAppLogStatus;
use Modules\Platform\Models\WhatsAppNotificationLog;
use Modules\Platform\Services\FonnteWhatsAppService;

/**
 * Queued job delivering a persisted WhatsApp notification log through FonnteWhatsAppService.
 */
class SendWhatsAppNotificationJob implements ShouldQueue
{
    use Queueable;

    /**
     * Maximum number of delivery attempts before failing permanently.
     */
    public int $tries = 3;

    /**
     * Retry backoff delays in seconds between failed delivery attempts.
     *
     * @var array<int, int>
     */
    public array $backoff = [10, 60];

    /**
     * Create a new queued notification delivery job.
     */
    public function __construct(
        public readonly int $notificationLogId,
    ) {}

    /**
     * Execute the queued Fonnte delivery for the referenced notification log.
     */
    public function handle(FonnteWhatsAppService $whatsAppService): void
    {
        $log = WhatsAppNotificationLog::query()
            ->withoutGlobalScope('company')
            ->find($this->notificationLogId);

        if (! $log instanceof WhatsAppNotificationLog) {
            return;
        }

        if ($log->status === WhatsAppLogStatus::Sent || $log->status === WhatsAppLogStatus::Skipped) {
            return;
        }

        $whatsAppService->deliverExistingLog($log);
    }
}

