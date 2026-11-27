<?php

declare(strict_types=1);

namespace Modules\Web\Data;

use Modules\Core\Data\VariantPricingResult;
use Modules\Core\Models\ProductVariant;

/**
 * Immutable catalog variant payload combining the active SKU variant with computed Core pricing.
 */
readonly class CatalogVariantData
{
    /**
     * Construct a catalog variant presentation item.
     */
    public function __construct(
        public ProductVariant $variant,
        public VariantPricingResult $pricing,
    ) {}
}

