<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Modules\Platform\Models\Concerns\ClearsLandingCmsCache;

/**
 * Bilingual customer testimonial managed via Backoffice CMS.
 *
 * @property int $id
 * @property string $author_name
 * @property string $author_role_id
 * @property string $author_role_en
 * @property string $company_name
 * @property string $quote_id
 * @property string $quote_en
 * @property int $rating
 * @property string|null $avatar_path
 * @property bool $is_featured
 * @property bool $is_active
 * @property int $sort_order
 */
class LandingTestimonial extends Model
{
    use ClearsLandingCmsCache;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'author_name',
        'author_role_id',
        'author_role_en',
        'company_name',
        'quote_id',
        'quote_en',
        'rating',
        'avatar_path',
        'is_featured',
        'is_active',
        'sort_order',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'is_featured' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Resolve the public storage URL for the testimonial avatar when uploaded.
     */
    public function resolvedAvatarUrl(): ?string
    {
        if (! is_string($this->avatar_path) || trim($this->avatar_path) === '') {
            return null;
        }

        return Storage::disk('public')->url($this->avatar_path);
    }
}

