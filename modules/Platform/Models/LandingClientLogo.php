<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Modules\Platform\Models\Concerns\ClearsLandingCmsCache;

/**
 * Represents a client or SME partner logo displayed in the Kledo-style social proof strip.
 *
 * @property int $id
 * @property string $name
 * @property string|null $industry
 * @property string|null $logo_path
 * @property string|null $website_url
 * @property bool $is_active
 * @property int $sort_order
 */
class LandingClientLogo extends Model
{
    use ClearsLandingCmsCache;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'industry',
        'logo_path',
        'website_url',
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
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Resolve the public storage URL for this client logo when uploaded.
     */
    public function resolvedLogoUrl(): ?string
    {
        if (! is_string($this->logo_path) || trim($this->logo_path) === '') {
            return null;
        }

        return Storage::disk('public')->url($this->logo_path);
    }
}

