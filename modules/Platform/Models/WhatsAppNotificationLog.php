<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Platform\Enums\WhatsAppEventType;
use Modules\Platform\Enums\WhatsAppLogStatus;

/**
 * Tenant-scoped audit log for automated and manual WhatsApp notifications dispatched via Fonnte.
 *
 * @property int $id
 * @property int $company_id
 * @property string $recipient_phone
 * @property WhatsAppEventType $event_type
 * @property string $message_body
 * @property string|null $reference_type
 * @property int|null $reference_id
 * @property WhatsAppLogStatus $status
 * @property array<string, mixed>|null $provider_response
 * @property string|null $error_message
 * @property Carbon|null $sent_at
 * @property Carbon|null $created_at
 */
class WhatsAppNotificationLog extends Model
{
    use BelongsToCompany;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'whatsapp_notification_logs';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'recipient_phone',
        'event_type',
        'message_body',
        'reference_type',
        'reference_id',
        'status',
        'provider_response',
        'error_message',
        'sent_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event_type' => WhatsAppEventType::class,
            'reference_id' => 'integer',
            'status' => WhatsAppLogStatus::class,
            'provider_response' => 'array',
            'sent_at' => 'datetime',
        ];
    }
}

