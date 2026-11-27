<?php

declare(strict_types=1);

namespace Modules\Membership\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\ProductVariant;
use Modules\Membership\Enums\MembershipPlanType;

/**
 * Defines a tenant membership package with duration, visit quota, pricing, and freeze rules.
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $product_variant_id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property MembershipPlanType $plan_type
 * @property int|null $duration_days
 * @property int|null $visit_quota
 * @property string $price
 * @property bool $allow_freeze
 * @property int $max_freeze_days
 * @property bool $is_active
 */
class MembershipPlan extends Model
{
    use BelongsToCompany;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'mem_plans';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'product_variant_id',
        'code',
        'name',
        'description',
        'plan_type',
        'duration_days',
        'visit_quota',
        'price',
        'allow_freeze',
        'max_freeze_days',
        'is_active',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'plan_type' => MembershipPlanType::class,
            'duration_days' => 'integer',
            'visit_quota' => 'integer',
            'price' => 'decimal:4',
            'allow_freeze' => 'boolean',
            'max_freeze_days' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Define the optional catalog product variant mapped to this membership plan.
     */
    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    /**
     * Define all member subscriptions enrolled in this plan.
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(MemberSubscription::class, 'membership_plan_id');
    }

    /**
     * Determine whether this plan tracks visit quotas.
     */
    public function usesVisitQuota(): bool
    {
        return in_array($this->plan_type, [MembershipPlanType::VisitQuota, MembershipPlanType::Hybrid], true);
    }

    /**
     * Determine whether this plan tracks calendar duration.
     */
    public function usesDuration(): bool
    {
        return in_array($this->plan_type, [MembershipPlanType::Duration, MembershipPlanType::Hybrid], true);
    }
}

