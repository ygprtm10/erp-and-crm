<?php

declare(strict_types=1);

namespace Modules\Core\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Enums\ProductType;

/**
 * Master catalog product supporting goods, F&B menu, services, and memberships.
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $category_id
 * @property string $name
 * @property string $slug
 * @property ProductType $type
 * @property bool $track_stock
 * @property bool $show_on_web
 * @property string|null $image_path
 * @property int|null $income_account_id
 * @property int|null $cogs_account_id
 * @property int|null $inventory_account_id
 */
class Product extends Model
{
    use BelongsToCompany;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'core_products';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'category_id',
        'name',
        'slug',
        'type',
        'track_stock',
        'show_on_web',
        'image_path',
        'income_account_id',
        'cogs_account_id',
        'inventory_account_id',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ProductType::class,
            'track_stock' => 'boolean',
            'show_on_web' => 'boolean',
        ];
    }

    /**
     * Define the category to which this product belongs.
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    /**
     * Define purchasable/sellable SKU variants belonging to this product.
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class, 'product_id');
    }

    /**
     * Define promotional discounts attached to variants of this product.
     */
    public function discounts(): HasManyThrough
    {
        return $this->hasManyThrough(
            ProductDiscount::class,
            ProductVariant::class,
            'product_id',
            'product_variant_id',
        );
    }

    /**
     * Extract two uppercase initials from the product name after stripping non-alphanumeric symbols.
     */
    public function getInitials(): string
    {
        $sanitized = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', (string) ($this->name ?? '')) ?? '';
        $trimmed = trim($sanitized);

        if ($trimmed === '') {
            return 'PR';
        }

        $words = preg_split('/\s+/u', $trimmed, -1, PREG_SPLIT_NO_EMPTY);

        if ($words === false || $words === []) {
            return 'PR';
        }

        if (count($words) >= 2) {
            $firstChar = mb_substr($words[0], 0, 1);
            $secondChar = mb_substr($words[1], 0, 1);

            return mb_strtoupper($firstChar.$secondChar);
        }

        return mb_strtoupper(mb_substr($words[0], 0, 2));
    }

    /**
     * Resolve the public storage URL for the optional product image, or null when unset.
     */
    public function getImageUrl(): ?string
    {
        $path = trim((string) ($this->image_path ?? ''));

        if ($path === '') {
            return null;
        }

        return Storage::disk('public')->url($path);
    }
}
