<?php

declare(strict_types=1);

namespace Modules\Web\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * Defines a tenant-configurable operational stage template for laundry order tracking.
 *
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property int $sort_order
 * @property bool $is_final_stage
 * @property bool $is_active
 */
class LaundryStageTemplate extends Model
{
    use BelongsToCompany;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'laundry_stage_templates';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'code',
        'name',
        'sort_order',
        'is_final_stage',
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
            'sort_order' => 'integer',
            'is_final_stage' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}

