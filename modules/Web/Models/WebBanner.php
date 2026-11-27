<?php

declare(strict_types=1);

namespace Modules\Web\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * Represents a promotional banner item displayed on a tenant's public storefront.
 *
 * @property int $id
 * @property int $company_id
 * @property string $title
 * @property string|null $subtitle
 * @property string|null $image_path
 * @property string|null $cta_label
 * @property string|null $cta_url
 * @property int $sort_order
 * @property bool $is_active
 */
class WebBanner extends Model
{
    use BelongsToCompany;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'web_banners';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'title',
        'subtitle',
        'image_path',
        'cta_label',
        'cta_url',
        'sort_order',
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
            'is_active' => 'boolean',
        ];
    }
}

