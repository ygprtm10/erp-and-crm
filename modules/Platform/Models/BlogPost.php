<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Modules\Platform\Enums\BlogPostStatus;
use Modules\Platform\Models\Concerns\ClearsLandingCmsCache;

/**
 * Bilingual SEO blog article managed via Backoffice CMS.
 *
 * @property int $id
 * @property int $blog_category_id
 * @property int|null $author_id
 * @property string $slug
 * @property string $title_id
 * @property string $title_en
 * @property string $excerpt_id
 * @property string $excerpt_en
 * @property string $content_id
 * @property string $content_en
 * @property string|null $cover_image_path
 * @property BlogPostStatus $status
 * @property Carbon|null $published_at
 * @property bool $is_featured
 * @property int $reading_time_minutes
 * @property int $views_count
 * @property string|null $meta_title_id
 * @property string|null $meta_title_en
 * @property string|null $meta_description_id
 * @property string|null $meta_description_en
 */
class BlogPost extends Model
{
    use ClearsLandingCmsCache;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'blog_category_id',
        'author_id',
        'slug',
        'title_id',
        'title_en',
        'excerpt_id',
        'excerpt_en',
        'content_id',
        'content_en',
        'cover_image_path',
        'status',
        'published_at',
        'is_featured',
        'reading_time_minutes',
        'views_count',
        'meta_title_id',
        'meta_title_en',
        'meta_description_id',
        'meta_description_en',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => BlogPostStatus::class,
            'published_at' => 'datetime',
            'is_featured' => 'boolean',
            'reading_time_minutes' => 'integer',
            'views_count' => 'integer',
        ];
    }

    /**
     * Automatically compute reading time and default publication timestamp when saving.
     */
    protected static function booted(): void
    {
        static::saving(function (self $post): void {
            /** Calculate reading time at ~200 words per minute from Indonesian or English body content. */
            $sourceHtml = trim((string) $post->content_id) !== ''
                ? (string) $post->content_id
                : (string) $post->content_en;
            $plainText = trim(preg_replace('/\s+/', ' ', strip_tags($sourceHtml)) ?? '');
            $wordCount = $plainText === '' ? 0 : str_word_count($plainText);
            $post->reading_time_minutes = max(1, (int) ceil($wordCount / 200));

            /** Populate published_at automatically if marked Published without an explicit timestamp. */
            $statusValue = $post->status instanceof BlogPostStatus
                ? $post->status
                : BlogPostStatus::tryFrom((string) $post->status);

            if ($statusValue === BlogPostStatus::Published && $post->published_at === null) {
                $post->published_at = now();
            }
        });
    }

    /**
     * Scope query to articles publicly visible right now (published, or scheduled with past/current published_at).
     */
    public function scopePublishedVisible(Builder $query): Builder
    {
        $now = now();

        return $query->where(function (Builder $nested) use ($now): void {
            $nested
                ->where(function (Builder $pub) use ($now): void {
                    $pub->where('status', BlogPostStatus::Published->value)
                        ->where(function (Builder $dateQuery) use ($now): void {
                            $dateQuery->whereNull('published_at')
                                ->orWhere('published_at', '<=', $now);
                        });
                })
                ->orWhere(function (Builder $sched) use ($now): void {
                    $sched->where('status', BlogPostStatus::Scheduled->value)
                        ->whereNotNull('published_at')
                        ->where('published_at', '<=', $now);
                });
        });
    }

    /**
     * Determine whether this article is currently visible to public visitors.
     */
    public function isPubliclyVisible(): bool
    {
        if ($this->status === BlogPostStatus::Published) {
            return $this->published_at === null || $this->published_at->lessThanOrEqualTo(now());
        }

        if ($this->status === BlogPostStatus::Scheduled) {
            return $this->published_at !== null && $this->published_at->lessThanOrEqualTo(now());
        }

        return false;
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
     * Return the owning blog category.
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(BlogCategory::class, 'blog_category_id');
    }

    /**
     * Return the optional author user account.
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}

