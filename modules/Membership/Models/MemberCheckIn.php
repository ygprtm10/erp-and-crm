<?php

declare(strict_types=1);

namespace Modules\Membership\Models;

use App\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Models\Branch;
use Modules\Core\Models\Contact;
use Modules\Membership\Enums\CheckInMethod;

/**
 * Records an individual member check-in and optional check-out visit against a subscription.
 *
 * @property int $id
 * @property int $company_id
 * @property int $subscription_id
 * @property int $contact_id
 * @property int|null $branch_id
 * @property Carbon $checked_in_at
 * @property Carbon|null $checked_out_at
 * @property CheckInMethod $method
 * @property int $visits_deducted
 * @property int|null $checked_in_by
 * @property string|null $notes
 */
class MemberCheckIn extends Model
{
    use BelongsToCompany;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'mem_checkins';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'subscription_id',
        'contact_id',
        'branch_id',
        'checked_in_at',
        'checked_out_at',
        'method',
        'visits_deducted',
        'checked_in_by',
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
            'checked_in_at' => 'datetime',
            'checked_out_at' => 'datetime',
            'method' => CheckInMethod::class,
            'visits_deducted' => 'integer',
        ];
    }

    /**
     * Define the subscription used for this check-in visit.
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(MemberSubscription::class, 'subscription_id');
    }

    /**
     * Define the CRM contact who checked in.
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    /**
     * Define the optional branch where the check-in occurred.
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /**
     * Define the staff user who recorded or verified this check-in.
     */
    public function checkedInBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by');
    }
}

