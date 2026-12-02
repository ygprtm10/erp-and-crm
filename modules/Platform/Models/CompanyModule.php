<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use App\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Platform\Enums\CompanyModuleStatus;

/**
 * Tracks module entitlements, trial/active status, expiration, and quota limits per company.
 *
 * @property int $id
 * @property int $company_id
 * @property int $module_id
 * @property CompanyModuleStatus $status
 * @property Carbon|null $activated_at
 * @property Carbon|null $expires_at
 * @property array<string, mixed>|null $limits
 * @property string|null $source
 * @property int|null $assigned_by
 * @property string|null $notes
 */
class CompanyModule extends Model
{
    use BelongsToCompany;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'module_id',
        'status',
        'activated_at',
        'expires_at',
        'limits',
        'source',
        'assigned_by',
        'notes',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CompanyModuleStatus::class,
            'activated_at' => 'datetime',
            'expires_at' => 'datetime',
            'limits' => 'array',
        ];
    }

    /**
     * Define the SaaS module definition referenced by this entitlement.
     */
    public function module(): BelongsTo
    {
        return $this->belongsTo(SaasModule::class, 'module_id');
    }

    /**
     * Define the platform administrator who last assigned or updated this entitlement manually.
     */
    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /**
     * Determine whether this entitlement currently grants active access matching Company::hasActiveModule().
     */
    public function isCurrentlyActive(): bool
    {
        if (! in_array($this->status, [CompanyModuleStatus::Active, CompanyModuleStatus::Trial], true)) {
            return false;
        }

        return $this->expires_at === null || $this->expires_at->greaterThan(now());
    }
}
