<?php

declare(strict_types=1);

namespace Modules\Core\Models;

use App\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Accounting\Models\Journal;
use Modules\Core\Enums\StockAdjustmentReason;
use Modules\Core\Traits\HasCompanyTags;

/**
 * Audited Stock Opname / Inventory Adjustment header tracking valuation impact, Tags, and optional Accounting journal.
 *
 * @property int $id
 * @property int $company_id
 * @property int $branch_id
 * @property string $adjustment_number
 * @property Carbon $adjustment_date
 * @property StockAdjustmentReason $reason
 * @property string|null $notes
 * @property string $total_value_impact
 * @property int|null $journal_entry_id
 * @property int|null $created_by
 */
class StockAdjustment extends Model
{
    use BelongsToCompany;
    use HasCompanyTags;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'inv_stock_adjustments';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'adjustment_number',
        'adjustment_date',
        'reason',
        'notes',
        'total_value_impact',
        'journal_entry_id',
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
            'adjustment_date' => 'date',
            'reason' => StockAdjustmentReason::class,
            'total_value_impact' => 'decimal:4',
            'journal_entry_id' => 'integer',
        ];
    }

    /**
     * Define the operational branch where this stock opname took place.
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /**
     * Define the user who recorded this stock adjustment.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Define the optional Accounting journal posted for this adjustment's valuation impact.
     */
    public function journal(): BelongsTo
    {
        return $this->belongsTo(Journal::class, 'journal_entry_id');
    }

    /**
     * Define the adjusted product variant line items.
     */
    public function items(): HasMany
    {
        return $this->hasMany(StockAdjustmentItem::class, 'stock_adjustment_id');
    }
}

