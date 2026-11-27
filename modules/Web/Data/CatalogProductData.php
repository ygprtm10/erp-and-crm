<?php

declare(strict_types=1);

namespace Modules\Web\Data;

use Illuminate\Support\Collection;
use Modules\Core\Models\Product;

/**
 * Immutable catalog product payload bundling a product with its active priced variants.
 */
readonly class CatalogProductData
{
    /**
     * Construct a catalog product presentation item.
     *
     * @param  Collection<int, CatalogVariantData>  $variants
     */
    public function __construct(
        public Product $product,
        public Collection $variants,
    ) {}
}

