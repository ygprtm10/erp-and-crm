<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Modules\Platform\Models\Concerns\ClearsLandingCmsCache;

/**
 * Bilingual Help Center tutorial article with view and helpfulness counters.
 *
 * @property int $id
 * @property int $help_category_id
 * @property string $slug
 * @property string $title_id
 * @property string $title_en
 * @property string|null $summary_id
 * @property string|null $summary_en
 * @property string $content_id
 * @property string $content_en
 * @property string|null $cover_image_path
 * @property bool $is_popular
 * @property bool $is_published
 * @property int $sort_order
 * @property int $views_count
 * @property int $helpful_yes_count
 * @property int $helpful_no_count
 */
class HelpArticle extends Model
{
    use ClearsLandingCmsCache;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'help_category_id',
        'slug',
        'title_id',
        'title_en',
        'summary_id',
        'summary_en',
        'content_id',
        'content_en',
        'cover_image_path',
        'is_popular',
        'is_published',
        'sort_order',
        'views_count',
        'helpful_yes_count',
        'helpful_no_count',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_popular' => 'boolean',
            'is_published' => 'boolean',
            'sort_order' => 'integer',
            'views_count' => 'integer',
            'helpful_yes_count' => 'integer',
            'helpful_no_count' => 'integer',
        ];
    }

    /**
     * Scope query to published articles inside active help categories.
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->where('is_published', true)
            ->whereHas('category', static fn (Builder $categoryQuery): Builder => $categoryQuery->where('is_active', true));
    }

    /**
     * Resolve the public storage URL for the cover image when uploaded.
     */
    public function resolvedCoverUrl(): ?string
    {
        if (! is_string($this->cover_image_path) || trim($this->cover_image_path) === '') {
            return null;
        }

        return Storage::disk('public')->url($this->cover_image_path);
    }

    /**
     * Return the owning help category.
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(HelpCategory::class, 'help_category_id');
    }
}

