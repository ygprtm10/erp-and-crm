<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Stores sanitized incoming Platform Midtrans webhook delivery logs for /backoffice observability.
 *
 * @property int $id
 * @property string $gateway
 * @property string|null $order_id
 * @property string|null $transaction_status
 * @property int|null $http_status
 * @property bool $signature_valid
 * @property string $processed_status
 * @property string|null $error_message
 * @property array<string, mixed>|null $payload
 * @property Carbon $received_at
 */
class PlatformWebhookLog extends Model
{
    /**
     * Default attribute values for incoming webhook logs.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'gateway' => 'midtrans',
        'signature_valid' => false,
        'processed_status' => 'received',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'gateway',
        'order_id',
        'transaction_status',
        'http_status',
        'signature_valid',
        'processed_status',
        'error_message',
        'payload',
        'received_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'http_status' => 'integer',
            'signature_valid' => 'boolean',
            'payload' => 'array',
            'received_at' => 'datetime',
        ];
    }
}
