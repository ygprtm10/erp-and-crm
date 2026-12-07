<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Records immutable Super Admin audit trail entries across /backoffice operations.
 *
 * @property int $id
 * @property int|null $admin_user_id
 * @property string $action
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property string $summary
 * @property array<string, mixed>|null $metadata
 * @property string|null $ip_address
 * @property Carbon $created_at
 */
class PlatformAuditLog extends Model
{
    /**
     * Disable updated_at because audit logs are append-only immutable records.
     */
    public const UPDATED_AT = null;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'admin_user_id',
        'action',
        'subject_type',
        'subject_id',
        'summary',
        'metadata',
        'ip_address',
        'created_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Define the Super Admin user who performed this audited action.
     */
    public function adminUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_user_id');
    }
}
