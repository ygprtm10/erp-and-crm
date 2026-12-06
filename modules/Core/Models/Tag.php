<?php

declare(strict_types=1);

namespace Modules\Core\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Tenant-scoped business division or transaction tag propagated into general ledger journals for P&L filtering.
 *
 * @property int $id
 * @property int $company_id
 * @property string $name
 * @property string $slug
 * @property string $color
 * @property bool $is_active
 */
class Tag extends Model
{
    use BelongsToCompany;

    /**
     * Supported Filament semantic badge colors for tags.
     *
     * @var array<string, string>
     */
    public const COLOR_OPTIONS = [
        'primary' => 'Utama (Primary)',
        'success' => 'Hijau (Success)',
        'info' => 'Biru (Info)',
        'warning' => 'Kuning (Warning)',
        'danger' => 'Merah (Danger)',
        'gray' => 'Netral (Gray)',
    ];

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tags';

    /**
     * Default attribute values applied to unsaved Tag instances.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'color' => 'primary',
        'is_active' => true,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'name',
        'slug',
        'color',
        'is_active',
    ];

    /**
     * Register model lifecycle hooks to ensure slug normalization on creation.
     */
    protected static function booted(): void
    {
        static::creating(static function (self $tag): void {
            if (trim((string) $tag->slug) === '') {
                $tag->slug = Str::slug((string) $tag->name);
            }

            if (! array_key_exists((string) $tag->color, self::COLOR_OPTIONS)) {
                $tag->color = 'primary';
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}

