<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Platform\Models\Concerns\ClearsLandingCmsCache;

/**
 * Bilingual Help Center category grouping self-service user guides.
 *
 * @property int $id
 * @property string $slug
 * @property string $icon
 * @property string $name_id
 * @property string $name_en
 * @property string|null $description_id
 * @property string|null $description_en
 * @property int $sort_order
 * @property bool $is_active
 */
class HelpCategory extends Model
{
    use ClearsLandingCmsCache;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'icon',
        'name_id',
        'name_en',
        'description_id',
        'description_en',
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

    /**
     * Return all help articles belonging to this category.
     */
    public function articles(): HasMany
    {
        return $this->hasMany(HelpArticle::class, 'help_category_id');
    }
}

