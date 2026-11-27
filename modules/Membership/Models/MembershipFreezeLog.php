<?php

declare(strict_types=1);

namespace Modules\Membership\Models;

use App\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Audit record capturing each subscription freeze and unfreeze cycle with days extended.
 *
 * @property int $id
 * @property int $company_id
 * @property int $subscription_id
 * @property Carbon $frozen_at
 * @property Carbon|null $planned_unfreeze_at
 * @property Carbon|null $unfrozen_at
 * @property int $days_extended
 * @property string $reason
 * @property int|null $created_by
 */
class MembershipFreezeLog extends Model
{
    use BelongsToCompany;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'mem_freeze_logs';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'subscription_id',
        'frozen_at',
        'planned_unfreeze_at',
        'unfrozen_at',
        'days_extended',
        'reason',
        'created_by',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'frozen_at' => 'datetime',
            'planned_unfreeze_at' => 'datetime',
            'unfrozen_at' => 'datetime',
            'days_extended' => 'integer',
        ];
    }

    /**
     * Define the parent member subscription associated with this freeze log.
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(MemberSubscription::class, 'subscription_id');
    }

    /**
     * Define the staff user who initiated the freeze request.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

