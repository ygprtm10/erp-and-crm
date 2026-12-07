<?php

declare(strict_types=1);

namespace Modules\Platform\Models\Concerns;

use Modules\Platform\Support\LandingCmsCache;

/**
 * Automatically invalidates cached public CMS datasets whenever a CMS model is created, updated, or deleted.
 */
trait ClearsLandingCmsCache
{
    /**
     * Register Eloquent lifecycle listeners for automatic cache invalidation.
     */
    public static function bootClearsLandingCmsCache(): void
    {
        static::saved(static function (): void {
            LandingCmsCache::flush();
        });

        static::deleted(static function (): void {
            LandingCmsCache::flush();
        });
    }
}

