<?php

declare(strict_types=1);

namespace Modules\Platform\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Modules\Platform\Models\Concerns\ClearsLandingCmsCache;

/**
 * Represents a managed public website image slot with bilingual upload instructions when empty.
 *
 * @property int $id
 * @property string $key
 * @property string $page_group
 * @property string $title_id
 * @property string $title_en
 * @property string $upload_instruction_id
 * @property string $upload_instruction_en
 * @property string $recommended_size
 * @property string $aspect_ratio
 * @property string|null $image_path
 * @property string|null $alt_text_id
 * @property string|null $alt_text_en
 * @property int $sort_order
 */
class LandingMediaSlot extends Model
{
    use ClearsLandingCmsCache;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'key',
        'page_group',
        'title_id',
        'title_en',
        'upload_instruction_id',
        'upload_instruction_en',
        'recommended_size',
        'aspect_ratio',
        'image_path',
        'alt_text_id',
        'alt_text_en',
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
            'sort_order' => 'integer',
        ];
    }

    /**
     * Determine whether a custom image file has been uploaded for this slot.
     */
    public function hasUploadedImage(): bool
    {
        return is_string($this->image_path) && trim($this->image_path) !== '';
    }

    /**
     * Resolve the public storage URL for the uploaded image if present.
     */
    public function resolvedImageUrl(): ?string
    {
        if (! $this->hasUploadedImage()) {
            return null;
        }

        return Storage::disk('public')->url((string) $this->image_path);
    }

    /**
     * Delete the physical uploaded file (when present) and revert this slot to placeholder mode.
     */
    public function resetToPlaceholder(): void
    {
        if ($this->hasUploadedImage()) {
            Storage::disk('public')->delete((string) $this->image_path);
        }

        $this->update([
            'image_path' => null,
        ]);
    }
}

