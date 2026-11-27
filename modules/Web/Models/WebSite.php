<?php

declare(strict_types=1);

namespace Modules\Web\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Modules\Web\Enums\WebAccentColor;

/**
 * Stores per-tenant public website branding, storefront toggles, and contact information.
 *
 * @property int $id
 * @property int $company_id
 * @property string $site_title
 * @property string|null $tagline
 * @property string|null $about_text
 * @property string|null $logo_path
 * @property string|null $hero_image_path
 * @property WebAccentColor $accent_color
 * @property string|null $whatsapp_number
 * @property string|null $instagram_url
 * @property string|null $address_display
 * @property string|null $opening_hours
 * @property string|null $meta_description
 * @property bool $is_published
 * @property bool $enable_online_order
 * @property bool $enable_whatsapp_inquiry
 */
class WebSite extends Model
{
    use BelongsToCompany;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'web_sites';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'site_title',
        'tagline',
        'about_text',
        'logo_path',
        'hero_image_path',
        'accent_color',
        'whatsapp_number',
        'instagram_url',
        'address_display',
        'opening_hours',
        'meta_description',
        'is_published',
        'enable_online_order',
        'enable_whatsapp_inquiry',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'accent_color' => WebAccentColor::class,
            'is_published' => 'boolean',
            'enable_online_order' => 'boolean',
            'enable_whatsapp_inquiry' => 'boolean',
        ];
    }
}

