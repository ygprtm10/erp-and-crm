<?php

declare(strict_types=1);

namespace Modules\Platform\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Centralizes cache keys and explicit invalidation for public website CMS datasets.
 */
final class LandingCmsCache
{
    /**
     * Static cache keys used by LandingPageDataService.
     *
     * @var list<string>
     */
    public const KEYS = [
        'platform.branding.v1',
        'platform.cms.site_settings',
        'platform.cms.media_slots',
        'platform.cms.client_logos',
        'platform.cms.testimonials',
        'platform.cms.faqs',
        'platform.cms.blog_categories',
        'platform.cms.help_categories',
        'platform.catalog.bundles.v1',
        'platform.catalog.modules.v1',
        'platform.catalog.promo_banners.v1',
    ];

    /**
     * Flush all cached CMS payloads so Backoffice updates appear immediately on public pages.
     */
    public static function flush(): void
    {
        foreach (self::KEYS as $key) {
            Cache::forget($key);
        }
    }
}

