<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use App\Models\Company;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Modules\Platform\Enums\FaqPlacement;
use Modules\Platform\Enums\SocialProofCountMode;
use Modules\Platform\Models\BlogCategory;
use Modules\Platform\Models\BlogPost;
use Modules\Platform\Models\HelpArticle;
use Modules\Platform\Models\HelpCategory;
use Modules\Platform\Models\LandingClientLogo;
use Modules\Platform\Models\LandingFaq;
use Modules\Platform\Models\LandingMediaSlot;
use Modules\Platform\Models\LandingSiteSetting;
use Modules\Platform\Models\LandingTestimonial;
use Modules\Platform\Models\SaasBundle;
use Modules\Platform\Models\SaasModule;
use Modules\Platform\Support\RichTextSanitizer;

/**
 * Prepares 100% pre-formatted, bilingual CMS and catalog payloads for zero-PHP public Blade views.
 */
class LandingPageDataService
{
    /**
     * Cache TTL in seconds for static CMS tables (automatically invalidated on model save/delete).
     */
    private const CACHE_TTL_SECONDS = 3600;

    /**
     * Optional injected catalog pricing and branding services (resolved lazily when constructed directly in unit tests).
     */
    public function __construct(
        private readonly ?SaasCatalogPricingService $catalogPricingService = null,
        private readonly ?PlatformBrandingService $brandingService = null,
    ) {}

    /**
     * Resolve the single-source-of-truth SaaS catalog pricing service.
     */
    private function catalogPricing(): SaasCatalogPricingService
    {
        return $this->catalogPricingService ?? app(SaasCatalogPricingService::class);
    }

    /**
     * Resolve the single-source-of-truth platform branding and theme color service.
     */
    private function branding(): PlatformBrandingService
    {
        return $this->brandingService ?? app(PlatformBrandingService::class);
    }

    /**
     * Return shared layout data for navbar, language switcher, footer, contact info, and default SEO.
     *
     * @return array<string, mixed>
     */
    public function getSharedLayoutData(string $locale, ?string $metaTitle = null, ?string $metaDescription = null, ?string $ogImage = null): array
    {
        $lang = $this->normalizeLocale($locale);
        $settings = $this->resolveSettings();

        $brandName = $settings->brand_name;
        $brandTagline = $this->pick($lang, $settings->brand_tagline_id, $settings->brand_tagline_en);
        $defaultTitle = $this->pick($lang, $settings->seo_meta_title_id, $settings->seo_meta_title_en) ?: $brandName;
        $defaultDescription = $this->pick($lang, $settings->seo_meta_description_id, $settings->seo_meta_description_en) ?: $brandTagline;

        $whatsappGreeting = $lang === 'en'
            ? "Hello {$brandName} team, I would like to learn more about your platform."
            : "Halo tim {$brandName}, saya ingin bertanya lebih lanjut mengenai platform ini.";

        $branding = $this->branding();

        return [
            'locale' => $lang,
            'brand' => [
                'name' => $brandName,
                'initials' => strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $brandName) ?: 'NE', 0, 2)),
                'tagline' => $brandTagline,
                'logo_light_url' => $branding->getLogoLightUrl(),
                'logo_dark_url' => $branding->getLogoDarkUrl(),
                'favicon_url' => $branding->getFaviconUrl(),
            ],
            'seo' => [
                'title' => $metaTitle !== null && trim($metaTitle) !== '' ? $metaTitle : $defaultTitle,
                'description' => $metaDescription !== null && trim($metaDescription) !== '' ? $metaDescription : $defaultDescription,
                'og_image' => $ogImage,
            ],
            'contact' => [
                'whatsapp_number' => $settings->whatsapp_number,
                'whatsapp_url' => $settings->whatsappUrl($whatsappGreeting),
                'support_email' => $settings->support_email,
                'office_address' => $settings->office_address,
                'instagram_url' => $settings->instagram_url,
                'linkedin_url' => $settings->linkedin_url,
                'youtube_url' => $settings->youtube_url,
            ],
            'navFeatures' => $this->buildMegaMenuFeatures($lang),
            'navSolutions' => $this->buildSolutionNavItems($lang),
            'localeSwitchUrls' => [
                'id' => route('platform.locale.switch', ['locale' => 'id']),
                'en' => route('platform.locale.switch', ['locale' => 'en']),
            ],
            'announcementPromos' => $this->buildAnnouncementPromos($lang),
            'isPricingPage' => request()->routeIs('platform.pricing'),
            'themePrimaryHex' => $this->branding()->getAppPrimaryColor(),
            'themeCssVariables' => $this->branding()->getLandingCssVariables(),
            'currentYear' => (string) now()->year,
        ];
    }

    /**
     * Build pre-formatted top announcement bar promo entries for all public website pages (zero PHP in Blade).
     *
     * @return list<array{
     *     code: string,
     *     headline: string,
     *     valid_until_text: string|null,
     *     cta_url: string
     * }>
     */
    private function buildAnnouncementPromos(string $lang): array
    {
        $pricingUrl = route('platform.pricing');

        return array_map(
            static fn (array $banner): array => [
                'code' => (string) $banner['code'],
                'headline' => (string) ($banner['headline'] ?? $banner['description'] ?? $banner['name']),
                'valid_until_text' => isset($banner['valid_until_text']) && is_string($banner['valid_until_text']) && $banner['valid_until_text'] !== ''
                    ? $banner['valid_until_text']
                    : null,
                'cta_url' => $pricingUrl,
            ],
            $this->catalogPricing()->getPublicPromoBanners($lang),
        );
    }

    /**
     * Assemble all pre-formatted sections for the main Kledo-style landing page (GET /).
     *
     * @return array<string, mixed>
     */
    public function getLandingPageData(string $locale): array
    {
        $lang = $this->normalizeLocale($locale);
        $settings = $this->resolveSettings();
        $media = $this->getMediaSlotsMap($lang);

        $bundles = $this->getPricingBundles($lang);
        $maxYearlySavingsPercent = 0;

        foreach ($bundles as $bundle) {
            $savingsPercent = (int) ($bundle['yearly_savings_percent'] ?? 0);
            if ($savingsPercent > $maxYearlySavingsPercent) {
                $maxYearlySavingsPercent = $savingsPercent;
            }
        }

        return [
            'hero' => [
                'badge' => $this->pick($lang, $settings->hero_badge_id, $settings->hero_badge_en),
                'title' => $this->pick($lang, $settings->hero_title_id, $settings->hero_title_en),
                'subtitle' => $this->pick($lang, $settings->hero_subtitle_id, $settings->hero_subtitle_en),
                'metrics' => [
                    [
                        'value' => $settings->metric_1_value,
                        'label' => $this->pick($lang, $settings->metric_1_label_id, $settings->metric_1_label_en),
                    ],
                    [
                        'value' => $settings->metric_2_value,
                        'label' => $this->pick($lang, $settings->metric_2_label_id, $settings->metric_2_label_en),
                    ],
                    [
                        'value' => $settings->metric_3_value,
                        'label' => $this->pick($lang, $settings->metric_3_label_id, $settings->metric_3_label_en),
                    ],
                ],
            ],
            'socialProof' => $this->buildSocialProofPayload($settings, $lang),
            'clientLogos' => $this->getClientLogos(),
            'advantages' => $this->buildLandingAdvantages($lang),
            'onboardingSteps' => $this->buildOnboardingSteps($lang),
            'showcaseTabs' => $this->buildFeatureShowcaseTabs($lang, $media),
            'bundles' => $bundles,
            'modules' => $this->getPricingModules($lang),
            'maxYearlySavingsPercent' => $maxYearlySavingsPercent,
            'testimonials' => $this->getTestimonials($lang, featuredOnly: true),
            'latestPosts' => $this->getLatestBlogPosts($lang, 3),
            'faqs' => $this->getFaqs($lang, 'landing'),
            'media' => $media,
        ];
    }

    /**
     * Assemble all feature sections and media slots for GET /fitur.
     *
     * @return array<string, mixed>
     */
    public function getFeaturesPageData(string $locale): array
    {
        $lang = $this->normalizeLocale($locale);
        $media = $this->getMediaSlotsMap($lang);

        return [
            'anchors' => [
                ['id' => 'penjualan', 'label' => $lang === 'en' ? 'Sales & /pay BYOG' : 'Penjualan & /pay BYOG'],
                ['id' => 'pos', 'label' => $lang === 'en' ? 'POS Cashier' : 'Kasir POS'],
                ['id' => 'pembelian-stok', 'label' => $lang === 'en' ? 'Purchasing & Inventory' : 'Pembelian & Stok'],
                ['id' => 'akuntansi', 'label' => $lang === 'en' ? 'Accounting & Divisions' : 'Akuntansi & Divisi'],
                ['id' => 'rbac-laporan', 'label' => $lang === 'en' ? 'Staff RBAC & Exports' : 'RBAC Staf & Ekspor'],
            ],
            'sections' => $this->buildFeatureDetailSections($lang, $media),
        ];
    }

    /**
     * Assemble industry solutions overview for GET /solusi.
     *
     * @return array<string, mixed>
     */
    public function getSolutionsIndexData(string $locale): array
    {
        $lang = $this->normalizeLocale($locale);
        $media = $this->getMediaSlotsMap($lang);

        return [
            'solutions' => array_values($this->buildIndustrySolutionsCatalog($lang, $media)),
        ];
    }

    /**
     * Assemble a single industry solution detail payload for GET /solusi/{slug}.
     *
     * @return array<string, mixed>|null
     */
    public function getSolutionDetailData(string $locale, string $slug): ?array
    {
        $lang = $this->normalizeLocale($locale);
        $media = $this->getMediaSlotsMap($lang);
        $catalog = $this->buildIndustrySolutionsCatalog($lang, $media);

        if (! isset($catalog[$slug])) {
            return null;
        }

        $others = array_values(array_filter(
            $catalog,
            static fn (array $item): bool => $item['slug'] !== $slug,
        ));

        return [
            'solution' => $catalog[$slug],
            'otherSolutions' => $others,
        ];
    }

    /**
     * Assemble pricing bundles, add-on modules, feature comparison matrix, and pricing FAQs for GET /harga.
     *
     * @return array<string, mixed>
     */
    public function getPricingPageData(string $locale): array
    {
        $lang = $this->normalizeLocale($locale);
        $bundles = $this->getPricingBundles($lang);
        $maxYearlySavingsPercent = 0;

        foreach ($bundles as $bundle) {
            $savingsPercent = (int) ($bundle['yearly_savings_percent'] ?? 0);
            if ($savingsPercent > $maxYearlySavingsPercent) {
                $maxYearlySavingsPercent = $savingsPercent;
            }
        }

        return [
            'bundles' => $bundles,
            'modules' => $this->getPricingModules($lang),
            'maxYearlySavingsPercent' => $maxYearlySavingsPercent,
            'matrix' => $this->catalogPricing()->buildComparisonMatrixFromBundles($bundles),
            'faqs' => $this->getFaqs($lang, 'pricing'),
        ];
    }

    /**
     * Assemble company mission, Zero Fund Holding BYOG pillars, showcase slot, and contacts for GET /tentang.
     *
     * @return array<string, mixed>
     */
    public function getAboutPageData(string $locale): array
    {
        $lang = $this->normalizeLocale($locale);
        $media = $this->getMediaSlotsMap($lang);

        $pillars = $lang === 'en'
            ? [
                [
                    'title' => 'Zero Fund Holding Architecture',
                    'summary' => 'Customer payments from invoices, /pay links, and POS settle directly into your own bank account or your own Midtrans merchant account (BYOG). We never hold, pool, or deduct transaction funds.',
                ],
                [
                    'title' => 'Strict Decimal Double-Entry Precision',
                    'summary' => 'Every monetary balance is persisted with DECIMAL(19,4) and computed using arbitrary-precision bcmath arithmetic so trial balances, COGS, and P&L statements always stay balanced.',
                ],
                [
                    'title' => 'Isolated Multi-Tenant Security & RBAC',
                    'summary' => 'Each company workspace is strictly isolated by company_id with granular Owner, Admin, Cashier, and Finance staff roles.',
                ],
            ]
            : [
                [
                    'title' => 'Arsitektur Zero Fund Holding (BYOG)',
                    'summary' => 'Seluruh pembayaran pelanggan dari invoice, tautan /pay, maupun kasir POS masuk 100% langsung ke rekening bank atau akun Midtrans milik bisnis Anda sendiri tanpa dana tertahan di platform.',
                ],
                [
                    'title' => 'Akuntansi Double-Entry Presisi Desimal',
                    'summary' => 'Setiap nilai transaksi disimpan dalam DECIMAL(19,4) dan dihitung dengan presisi bcmath agar jurnal otomatis, HPP, Neraca, dan Laba Rugi selalu seimbang tanpa selisih pembulatan.',
                ],
                [
                    'title' => 'Isolasi Multi-Tenant Ketat & RBAC Staf',
                    'summary' => 'Data setiap perusahaan terisolasi ketat berbasis company_id lengkap dengan pembagian hak akses peran Owner, Admin, Kasir, dan Keuangan.',
                ],
            ];

        return [
            'mediaSlot' => $media['about_showcase'],
            'pillars' => $pillars,
        ];
    }

    /**
     * Assemble blog index categories, optional featured post, and paginated published posts for GET /blog.
     *
     * @return array<string, mixed>
     */
    public function getBlogIndexData(string $locale, ?string $categorySlug, ?string $search): array
    {
        $lang = $this->normalizeLocale($locale);
        $cleanSearch = is_string($search) ? trim($search) : '';
        $cleanCategory = is_string($categorySlug) ? trim($categorySlug) : '';

        if (! Schema::hasTable('blog_posts') || ! Schema::hasTable('blog_categories')) {
            return [
                'categories' => [],
                'featuredPost' => null,
                'posts' => [],
                'paginator' => null,
                'activeCategory' => $cleanCategory,
                'searchQuery' => $cleanSearch,
            ];
        }

        $categoryRows = $this->rememberPlainArray('platform.cms.blog_categories', static function (): array {
            return BlogCategory::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('name_id')
                ->get()
                ->map(static fn (BlogCategory $category): array => [
                    'slug' => (string) $category->slug,
                    'name_id' => (string) $category->name_id,
                    'name_en' => (string) $category->name_en,
                ])
                ->values()
                ->all();
        });

        $categories = array_map(fn (array $category): array => [
            'slug' => (string) $category['slug'],
            'name' => $this->pick($lang, (string) $category['name_id'], (string) $category['name_en']),
            'url' => route('platform.blog.index', ['kategori' => (string) $category['slug']]),
            'is_active' => $cleanCategory === (string) $category['slug'],
        ], $categoryRows);

        $featuredPost = null;
        $featuredId = null;

        if ($cleanCategory === '' && $cleanSearch === '') {
            $featuredModel = BlogPost::query()
                ->with(['category', 'author'])
                ->publishedVisible()
                ->where('is_featured', true)
                ->orderByDesc('published_at')
                ->first();

            if ($featuredModel instanceof BlogPost) {
                $featuredId = $featuredModel->getKey();
                $featuredPost = $this->formatBlogPostCard($featuredModel, $lang);
            }
        }

        $query = BlogPost::query()
            ->with(['category', 'author'])
            ->publishedVisible()
            ->orderByDesc('published_at')
            ->orderByDesc('id');

        if ($featuredId !== null) {
            $query->where('id', '!=', $featuredId);
        }

        if ($cleanCategory !== '') {
            $query->whereHas('category', static function ($catQuery) use ($cleanCategory): void {
                $catQuery->where('slug', $cleanCategory)->where('is_active', true);
            });
        }

        if ($cleanSearch !== '') {
            $like = '%'.$cleanSearch.'%';
            $query->where(static function ($searchQuery) use ($like): void {
                $searchQuery
                    ->where('title_id', 'like', $like)
                    ->orWhere('title_en', 'like', $like)
                    ->orWhere('excerpt_id', 'like', $like)
                    ->orWhere('excerpt_en', 'like', $like);
            });
        }

        /** @var LengthAwarePaginator $paginator */
        $paginator = $query->paginate(9)->withQueryString();

        $posts = collect($paginator->items())
            ->map(fn (BlogPost $post): array => $this->formatBlogPostCard($post, $lang))
            ->values()
            ->all();

        return [
            'categories' => $categories,
            'featuredPost' => $featuredPost,
            'posts' => $posts,
            'paginator' => $paginator,
            'activeCategory' => $cleanCategory,
            'searchQuery' => $cleanSearch,
        ];
    }

    /**
     * Assemble a single publicly visible blog post, sanitized HTML body, SEO meta, and 3 related posts.
     *
     * @return array<string, mixed>|null
     */
    public function getBlogDetailData(string $locale, string $slug): ?array
    {
        $lang = $this->normalizeLocale($locale);

        if (! Schema::hasTable('blog_posts')) {
            return null;
        }

        $post = BlogPost::query()
            ->with(['category', 'author'])
            ->publishedVisible()
            ->where('slug', $slug)
            ->first();

        if (! $post instanceof BlogPost) {
            return null;
        }

        $post->increment('views_count');

        $relatedPosts = BlogPost::query()
            ->with(['category', 'author'])
            ->publishedVisible()
            ->where('id', '!=', $post->getKey())
            ->orderByRaw('CASE WHEN blog_category_id = ? THEN 0 ELSE 1 END', [$post->blog_category_id])
            ->orderByDesc('published_at')
            ->limit(3)
            ->get()
            ->map(fn (BlogPost $related): array => $this->formatBlogPostCard($related, $lang))
            ->values()
            ->all();

        $title = $this->pick($lang, $post->title_id, $post->title_en);
        $excerpt = $this->pick($lang, $post->excerpt_id, $post->excerpt_en);
        $rawContent = $this->pick($lang, $post->content_id, $post->content_en);
        $metaTitle = $this->pick($lang, $post->meta_title_id, $post->meta_title_en) ?: $title;
        $metaDescription = $this->pick($lang, $post->meta_description_id, $post->meta_description_en) ?: $excerpt;

        return [
            'post' => [
                'id' => $post->getKey(),
                'slug' => $post->slug,
                'title' => $title,
                'excerpt' => $excerpt,
                'content_html' => RichTextSanitizer::sanitize($rawContent),
                'cover_url' => $post->resolvedCoverUrl(),
                'category_name' => $post->category ? $this->pick($lang, $post->category->name_id, $post->category->name_en) : '',
                'category_url' => $post->category ? route('platform.blog.index', ['kategori' => $post->category->slug]) : route('platform.blog.index'),
                'author_name' => $post->author?->name ?? __('landing.blog.editorial_team'),
                'published_date' => $this->formatLocalizedDate($post->published_at ?? $post->created_at, $lang),
                'reading_time_label' => __('landing.blog.reading_time', ['minutes' => $post->reading_time_minutes]),
                'share_url' => route('platform.blog.show', ['slug' => $post->slug]),
            ],
            'seo' => [
                'title' => $metaTitle,
                'description' => $metaDescription,
                'og_image' => $post->resolvedCoverUrl(),
            ],
            'relatedPosts' => $relatedPosts,
        ];
    }

    /**
     * Assemble Help Center landing categories, popular articles, and optional search results for GET /bantuan.
     *
     * @return array<string, mixed>
     */
    public function getHelpCenterIndexData(string $locale, ?string $search): array
    {
        $lang = $this->normalizeLocale($locale);
        $cleanSearch = is_string($search) ? trim($search) : '';

        if (! Schema::hasTable('help_categories') || ! Schema::hasTable('help_articles')) {
            return [
                'categories' => [],
                'popularArticles' => [],
                'searchQuery' => $cleanSearch,
                'searchResults' => [],
            ];
        }

        $categories = HelpCategory::query()
            ->where('is_active', true)
            ->withCount(['articles as published_articles_count' => static fn ($q) => $q->where('is_published', true)])
            ->orderBy('sort_order')
            ->orderBy('name_id')
            ->get()
            ->map(fn (HelpCategory $category): array => [
                'slug' => $category->slug,
                'icon' => $category->icon,
                'name' => $this->pick($lang, $category->name_id, $category->name_en),
                'description' => $this->pick($lang, $category->description_id, $category->description_en),
                'articles_count' => (int) ($category->published_articles_count ?? 0),
                'articles_count_label' => __('landing.help.articles_count', ['count' => (int) ($category->published_articles_count ?? 0)]),
                'url' => route('platform.help.category', ['categorySlug' => $category->slug]),
            ])
            ->values()
            ->all();

        $popularArticles = HelpArticle::query()
            ->with('category')
            ->published()
            ->where('is_popular', true)
            ->orderBy('sort_order')
            ->orderByDesc('views_count')
            ->limit(6)
            ->get()
            ->map(fn (HelpArticle $article): array => $this->formatHelpArticleSummary($article, $lang))
            ->values()
            ->all();

        $searchResults = [];

        if ($cleanSearch !== '') {
            $like = '%'.$cleanSearch.'%';
            $searchResults = HelpArticle::query()
                ->with('category')
                ->published()
                ->where(static function ($q) use ($like): void {
                    $q->where('title_id', 'like', $like)
                        ->orWhere('title_en', 'like', $like)
                        ->orWhere('summary_id', 'like', $like)
                        ->orWhere('summary_en', 'like', $like)
                        ->orWhere('content_id', 'like', $like)
                        ->orWhere('content_en', 'like', $like);
                })
                ->orderByDesc('is_popular')
                ->orderBy('sort_order')
                ->limit(20)
                ->get()
                ->map(fn (HelpArticle $article): array => $this->formatHelpArticleSummary($article, $lang))
                ->values()
                ->all();
        }

        return [
            'categories' => $categories,
            'popularArticles' => $popularArticles,
            'searchQuery' => $cleanSearch,
            'searchResults' => $searchResults,
        ];
    }

    /**
     * Assemble a single Help Center category listing and sidebar navigation for GET /bantuan/{categorySlug}.
     *
     * @return array<string, mixed>|null
     */
    public function getHelpCategoryData(string $locale, string $categorySlug): ?array
    {
        $lang = $this->normalizeLocale($locale);

        if (! Schema::hasTable('help_categories')) {
            return null;
        }

        $category = HelpCategory::query()
            ->where('slug', $categorySlug)
            ->where('is_active', true)
            ->first();

        if (! $category instanceof HelpCategory) {
            return null;
        }

        $sidebarCategories = HelpCategory::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (HelpCategory $item): array => [
                'slug' => $item->slug,
                'name' => $this->pick($lang, $item->name_id, $item->name_en),
                'url' => route('platform.help.category', ['categorySlug' => $item->slug]),
                'is_active' => $item->slug === $category->slug,
            ])
            ->values()
            ->all();

        $articles = HelpArticle::query()
            ->with('category')
            ->where('help_category_id', $category->getKey())
            ->where('is_published', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (HelpArticle $article): array => $this->formatHelpArticleSummary($article, $lang))
            ->values()
            ->all();

        return [
            'category' => [
                'slug' => $category->slug,
                'name' => $this->pick($lang, $category->name_id, $category->name_en),
                'description' => $this->pick($lang, $category->description_id, $category->description_en),
            ],
            'sidebarCategories' => $sidebarCategories,
            'articles' => $articles,
        ];
    }

    /**
     * Assemble a published Help Center tutorial article, sibling navigation, and feedback state.
     *
     * @return array<string, mixed>|null
     */
    public function getHelpArticleData(string $locale, string $categorySlug, string $articleSlug, ?string $votedChoice): ?array
    {
        $lang = $this->normalizeLocale($locale);

        if (! Schema::hasTable('help_categories') || ! Schema::hasTable('help_articles')) {
            return null;
        }

        $category = HelpCategory::query()
            ->where('slug', $categorySlug)
            ->where('is_active', true)
            ->first();

        if (! $category instanceof HelpCategory) {
            return null;
        }

        $article = HelpArticle::query()
            ->where('help_category_id', $category->getKey())
            ->where('slug', $articleSlug)
            ->where('is_published', true)
            ->first();

        if (! $article instanceof HelpArticle) {
            return null;
        }

        $article->increment('views_count');

        $sidebarCategories = HelpCategory::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (HelpCategory $item): array => [
                'slug' => $item->slug,
                'name' => $this->pick($lang, $item->name_id, $item->name_en),
                'url' => route('platform.help.category', ['categorySlug' => $item->slug]),
                'is_active' => $item->slug === $category->slug,
            ])
            ->values()
            ->all();

        $siblingArticles = HelpArticle::query()
            ->where('help_category_id', $category->getKey())
            ->where('is_published', true)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (HelpArticle $sibling): array => [
                'slug' => $sibling->slug,
                'title' => $this->pick($lang, $sibling->title_id, $sibling->title_en),
                'url' => route('platform.help.show', ['categorySlug' => $category->slug, 'articleSlug' => $sibling->slug]),
                'is_active' => $sibling->slug === $article->slug,
            ])
            ->values()
            ->all();

        $title = $this->pick($lang, $article->title_id, $article->title_en);
        $summary = $this->pick($lang, $article->summary_id, $article->summary_en);

        return [
            'category' => [
                'slug' => $category->slug,
                'name' => $this->pick($lang, $category->name_id, $category->name_en),
                'url' => route('platform.help.category', ['categorySlug' => $category->slug]),
            ],
            'article' => [
                'id' => $article->getKey(),
                'slug' => $article->slug,
                'title' => $title,
                'summary' => $summary,
                'content_html' => RichTextSanitizer::sanitize($this->pick($lang, $article->content_id, $article->content_en)),
                'cover_url' => $article->resolvedCoverUrl(),
                'updated_date' => $this->formatLocalizedDate($article->updated_at, $lang),
                'helpful_yes_count' => (int) $article->helpful_yes_count,
                'helpful_no_count' => (int) $article->helpful_no_count,
                'feedback_url' => route('platform.help.feedback', [
                    'categorySlug' => $category->slug,
                    'articleSlug' => $article->slug,
                ]),
                'voted_choice' => $votedChoice,
            ],
            'sidebarCategories' => $sidebarCategories,
            'siblingArticles' => $siblingArticles,
            'seo' => [
                'title' => $title,
                'description' => $summary !== '' ? $summary : $title,
            ],
        ];
    }

    /**
     * Format a decimal monetary string into an Indonesian Rupiah label using strict bcmath (zero float usage).
     */
    public function formatRupiah(string $decimalAmount, string $locale = 'id'): string
    {
        $normalized = is_numeric($decimalAmount) ? $decimalAmount : '0';
        $isNegative = str_starts_with(trim($normalized), '-');
        $absolute = ltrim(trim($normalized), '+-');

        /** Round to whole Rupiah strictly via bcmath string arithmetic. */
        $roundedInteger = bcadd($absolute, '0.5', 0);
        $separator = $locale === 'en' ? ',' : '.';
        $formatted = $this->insertThousandsSeparator($roundedInteger, $separator);

        return ($isNegative ? '-Rp ' : 'Rp ').$formatted;
    }

    /**
     * Compute annual 35%-discounted monthly and yearly pricing strictly via bcmath.
     *
     * @return array{
     *     monthly_price: string,
     *     annual_monthly_price: string,
     *     annual_total_price: string,
     *     annual_savings: string
     * }
     */
    public function calculateAnnualDiscountPricing(string $monthlyPrice): array
    {
        $cleanMonthly = is_numeric($monthlyPrice) ? bcadd($monthlyPrice, '0', 4) : '0.0000';
        $annualMonthly = bcdiv(bcmul($cleanMonthly, '65', 4), '100', 4);
        $annualTotal = bcmul($annualMonthly, '12', 4);
        $regularYearly = bcmul($cleanMonthly, '12', 4);
        $savings = bcsub($regularYearly, $annualTotal, 4);

        return [
            'monthly_price' => $cleanMonthly,
            'annual_monthly_price' => $annualMonthly,
            'annual_total_price' => $annualTotal,
            'annual_savings' => $savings,
        ];
    }

    /**
     * Remember a plain-array payload in cache safely under Laravel 12's serializable_classes=false default.
     * Automatically self-heals if a legacy serialized PHP object (__PHP_Incomplete_Class) is present.
     *
     * @param  callable(): array<mixed>  $resolver
     * @return array<mixed>
     */
    private function rememberPlainArray(string $key, callable $resolver): array
    {
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        if ($cached !== null) {
            Cache::forget($key);
        }

        $fresh = $resolver();
        Cache::put($key, $fresh, self::CACHE_TTL_SECONDS);

        return $fresh;
    }

    /**
     * Resolve the singleton LandingSiteSetting from plain-array cache or fallback defaults safely.
     */
    private function resolveSettings(): LandingSiteSetting
    {
        if (! Schema::hasTable('landing_site_settings')) {
            return new LandingSiteSetting(LandingSiteSetting::defaultAttributes());
        }

        $attributes = $this->rememberPlainArray('platform.cms.site_settings', static function (): array {
            $record = LandingSiteSetting::query()->first();

            if (! $record instanceof LandingSiteSetting) {
                return LandingSiteSetting::defaultAttributes();
            }

            $raw = $record->getAttributes();
            $defaults = LandingSiteSetting::defaultAttributes();
            $payload = [];

            foreach (array_keys($defaults) as $field) {
                $payload[$field] = array_key_exists($field, $raw) ? $raw[$field] : $defaults[$field];
            }

            $payload['social_proof_enabled'] = (bool) $payload['social_proof_enabled'];
            $payload['social_proof_base_count'] = (int) $payload['social_proof_base_count'];
            $payload['social_proof_count_mode'] = (string) ($payload['social_proof_count_mode'] ?? SocialProofCountMode::Manual->value);

            return $payload;
        });

        return new LandingSiteSetting($attributes);
    }

    /**
     * Compute the Kledo-style social proof counter live so auto_plus_base immediately reflects new companies.
     *
     * @return array{enabled: bool, count: int, formatted_count: string, prefix: string, suffix: string, full_headline: string}
     */
    private function buildSocialProofPayload(LandingSiteSetting $settings, string $lang): array
    {
        $enabled = (bool) $settings->social_proof_enabled;
        $base = max(0, (int) $settings->social_proof_base_count);
        $mode = $settings->social_proof_count_mode instanceof SocialProofCountMode
            ? $settings->social_proof_count_mode
            : (SocialProofCountMode::tryFrom((string) $settings->social_proof_count_mode) ?? SocialProofCountMode::Manual);

        $companyCount = ($mode === SocialProofCountMode::AutoPlusBase && Schema::hasTable('companies'))
            ? Company::query()->count()
            : 0;

        $total = $base + $companyCount;
        $formattedCount = ($lang === 'en'
            ? number_format($total, 0, '.', ',')
            : number_format($total, 0, ',', '.')).'+';

        $prefix = $this->pick($lang, $settings->social_proof_prefix_id, $settings->social_proof_prefix_en);
        $suffix = $this->pick($lang, $settings->social_proof_suffix_id, $settings->social_proof_suffix_en);

        return [
            'enabled' => $enabled,
            'count' => $total,
            'formatted_count' => $formattedCount,
            'prefix' => $prefix,
            'suffix' => $suffix,
            'full_headline' => trim("{$prefix} {$formattedCount} {$suffix}"),
        ];
    }

    /**
     * Load all managed media slots keyed by slot key with safe fallback definitions when unseeded.
     *
     * @return array<string, array<string, mixed>>
     */
    private function getMediaSlotsMap(string $lang): array
    {
        $defaults = $this->defaultMediaSlotDefinitions();
        $recordsByKey = [];

        if (Schema::hasTable('landing_media_slots')) {
            $recordsByKey = $this->rememberPlainArray('platform.cms.media_slots', static function (): array {
                $rows = [];

                foreach (LandingMediaSlot::query()->orderBy('sort_order')->get() as $slot) {
                    $rows[(string) $slot->key] = [
                        'page_group' => (string) $slot->page_group,
                        'title_id' => (string) $slot->title_id,
                        'title_en' => (string) $slot->title_en,
                        'upload_instruction_id' => (string) $slot->upload_instruction_id,
                        'upload_instruction_en' => (string) $slot->upload_instruction_en,
                        'recommended_size' => (string) $slot->recommended_size,
                        'aspect_ratio' => (string) $slot->aspect_ratio,
                        'alt_text_id' => $slot->alt_text_id !== null ? (string) $slot->alt_text_id : null,
                        'alt_text_en' => $slot->alt_text_en !== null ? (string) $slot->alt_text_en : null,
                        'image_url' => $slot->resolvedImageUrl(),
                        'has_image' => $slot->hasUploadedImage(),
                    ];
                }

                return $rows;
            });
        }

        $mapped = [];

        foreach ($defaults as $key => $fallback) {
            /** @var array<string, mixed>|null $record */
            $record = isset($recordsByKey[$key]) && is_array($recordsByKey[$key]) ? $recordsByKey[$key] : null;

            $title = $record !== null
                ? $this->pick($lang, (string) ($record['title_id'] ?? ''), (string) ($record['title_en'] ?? ''))
                : $this->pick($lang, $fallback['title_id'], $fallback['title_en']);
            $instruction = $record !== null
                ? $this->pick($lang, (string) ($record['upload_instruction_id'] ?? ''), (string) ($record['upload_instruction_en'] ?? ''))
                : $this->pick($lang, $fallback['upload_instruction_id'], $fallback['upload_instruction_en']);
            $alt = $record !== null
                ? ($this->pick($lang, isset($record['alt_text_id']) ? (string) $record['alt_text_id'] : null, isset($record['alt_text_en']) ? (string) $record['alt_text_en'] : null) ?: $title)
                : $title;

            $mapped[$key] = [
                'key' => $key,
                'page_group' => $record !== null ? (string) ($record['page_group'] ?? $fallback['page_group']) : $fallback['page_group'],
                'title' => $title,
                'instruction' => $instruction,
                'recommended_size' => $record !== null ? (string) ($record['recommended_size'] ?? $fallback['recommended_size']) : $fallback['recommended_size'],
                'aspect_ratio' => $record !== null ? (string) ($record['aspect_ratio'] ?? $fallback['aspect_ratio']) : $fallback['aspect_ratio'],
                'image_url' => $record !== null && is_string($record['image_url'] ?? null) ? $record['image_url'] : null,
                'has_image' => $record !== null && (bool) ($record['has_image'] ?? false),
                'alt' => $alt,
            ];
        }

        return $mapped;
    }

    /**
     * Load active client logos for the social proof strip (falling back to 5 placeholder entries when empty).
     *
     * @return list<array{name: string, industry: string, logo_url: ?string, website_url: ?string, has_logo: bool}>
     */
    private function getClientLogos(): array
    {
        if (Schema::hasTable('landing_client_logos')) {
            $logos = $this->rememberPlainArray('platform.cms.client_logos', static function (): array {
                return LandingClientLogo::query()
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get()
                    ->map(static fn (LandingClientLogo $logo): array => [
                        'name' => (string) $logo->name,
                        'industry' => (string) ($logo->industry ?? ''),
                        'logo_url' => $logo->resolvedLogoUrl(),
                        'website_url' => $logo->website_url !== null ? (string) $logo->website_url : null,
                        'has_logo' => $logo->resolvedLogoUrl() !== null,
                    ])
                    ->values()
                    ->all();
            });

            if ($logos !== []) {
                return $logos;
            }
        }

        return [
            ['name' => 'Rusunawa Sejahtera', 'industry' => 'Properti & Multi-Unit', 'logo_url' => null, 'website_url' => null, 'has_logo' => false],
            ['name' => 'Toko Maju Bersama', 'industry' => 'Retail & Grosir', 'logo_url' => null, 'website_url' => null, 'has_logo' => false],
            ['name' => 'CV Mandiri Jasa', 'industry' => 'Jasa Profesional', 'logo_url' => null, 'website_url' => null, 'has_logo' => false],
            ['name' => 'Kopi Nusantara POS', 'industry' => 'F&B & Kasir', 'logo_url' => null, 'website_url' => null, 'has_logo' => false],
            ['name' => 'Karya Logistik UMKM', 'industry' => 'Distribusi & Stok', 'logo_url' => null, 'website_url' => null, 'has_logo' => false],
        ];
    }

    /**
     * Load active customer testimonials localized for the requested language.
     *
     * @return list<array<string, mixed>>
     */
    private function getTestimonials(string $lang, bool $featuredOnly = false): array
    {
        if (! Schema::hasTable('landing_testimonials')) {
            return [];
        }

        $items = $this->rememberPlainArray('platform.cms.testimonials', static function (): array {
            return LandingTestimonial::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(static fn (LandingTestimonial $item): array => [
                    'author_name' => (string) $item->author_name,
                    'author_role_id' => (string) $item->author_role_id,
                    'author_role_en' => (string) $item->author_role_en,
                    'company_name' => (string) $item->company_name,
                    'quote_id' => (string) $item->quote_id,
                    'quote_en' => (string) $item->quote_en,
                    'rating' => max(1, min(5, (int) $item->rating)),
                    'avatar_url' => $item->resolvedAvatarUrl(),
                    'is_featured' => (bool) $item->is_featured,
                ])
                ->values()
                ->all();
        });

        if ($featuredOnly) {
            $featured = array_values(array_filter(
                $items,
                static fn (array $item): bool => (bool) ($item['is_featured'] ?? false),
            ));

            if ($featured !== []) {
                $items = $featured;
            }
        }

        return array_values(array_map(fn (array $item): array => [
            'author_name' => (string) $item['author_name'],
            'author_role' => $this->pick($lang, (string) $item['author_role_id'], (string) $item['author_role_en']),
            'company_name' => (string) $item['company_name'],
            'quote' => $this->pick($lang, (string) $item['quote_id'], (string) $item['quote_en']),
            'rating' => max(1, min(5, (int) $item['rating'])),
            'avatar_url' => is_string($item['avatar_url'] ?? null) ? $item['avatar_url'] : null,
            'initials' => strtoupper(substr(trim((string) $item['author_name']), 0, 2)),
        ], $items));
    }

    /**
     * Load active FAQs filtered by page placement ('landing' or 'pricing').
     *
     * @return list<array{id: int, question: string, answer: string}>
     */
    private function getFaqs(string $lang, string $targetPage): array
    {
        if (! Schema::hasTable('landing_faqs')) {
            return [];
        }

        $allFaqs = $this->rememberPlainArray('platform.cms.faqs', static function (): array {
            return LandingFaq::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(static fn (LandingFaq $faq): array => [
                    'id' => (int) $faq->getKey(),
                    'placement' => $faq->placement instanceof FaqPlacement ? $faq->placement->value : (string) $faq->placement,
                    'question_id' => (string) $faq->question_id,
                    'question_en' => (string) $faq->question_en,
                    'answer_id' => (string) $faq->answer_id,
                    'answer_en' => (string) $faq->answer_en,
                ])
                ->values()
                ->all();
        });

        $allowedPlacements = $targetPage === 'pricing'
            ? [FaqPlacement::Pricing->value, FaqPlacement::Both->value]
            : [FaqPlacement::Landing->value, FaqPlacement::Both->value];

        $filtered = array_values(array_filter(
            $allFaqs,
            static fn (array $faq): bool => in_array((string) ($faq['placement'] ?? ''), $allowedPlacements, true),
        ));

        return array_map(fn (array $faq): array => [
            'id' => (int) $faq['id'],
            'question' => $this->pick($lang, (string) $faq['question_id'], (string) $faq['question_en']),
            'answer' => $this->pick($lang, (string) $faq['answer_id'], (string) $faq['answer_en']),
        ], $filtered);
    }

    /**
     * Load dynamic SaaS bundles directly from the single-source-of-truth SaasCatalogPricingService.
     *
     * @return list<array<string, mixed>>
     */
    private function getPricingBundles(string $lang): array
    {
        return array_map(
            static function (array $bundle): array {
                return array_merge($bundle, [
                    'is_featured' => (bool) ($bundle['is_popular'] ?? false),
                    'formatted_monthly_price' => (string) $bundle['monthly_effective_formatted'],
                    'formatted_annual_monthly_price' => (string) $bundle['yearly_monthly_equivalent_formatted'],
                    'formatted_annual_total_price' => (string) $bundle['yearly_effective_formatted'],
                    'formatted_annual_savings' => (string) $bundle['yearly_savings_formatted'],
                    'included_modules' => $bundle['modules'],
                ]);
            },
            $this->catalogPricing()->getActiveBundles($lang, forLandingOnly: true),
        );
    }

    /**
     * Load dynamic add-on modules directly from the single-source-of-truth SaasCatalogPricingService.
     *
     * @return list<array<string, mixed>>
     */
    private function getPricingModules(string $lang): array
    {
        return array_map(
            static function (array $module): array {
                return array_merge($module, [
                    'formatted_monthly_price' => (string) $module['monthly_effective_formatted'],
                ]);
            },
            $this->catalogPricing()->getActiveModules($lang, forLandingOnly: true),
        );
    }

    /**
     * Load the latest publicly visible blog posts for the landing page preview strip.
     *
     * @return list<array<string, mixed>>
     */
    private function getLatestBlogPosts(string $lang, int $limit): array
    {
        if (! Schema::hasTable('blog_posts')) {
            return [];
        }

        return BlogPost::query()
            ->with(['category', 'author'])
            ->publishedVisible()
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (BlogPost $post): array => $this->formatBlogPostCard($post, $lang))
            ->values()
            ->all();
    }

    /**
     * Format a BlogPost model into a zero-PHP card payload.
     *
     * @return array<string, mixed>
     */
    private function formatBlogPostCard(BlogPost $post, string $lang): array
    {
        return [
            'slug' => $post->slug,
            'title' => $this->pick($lang, $post->title_id, $post->title_en),
            'excerpt' => $this->pick($lang, $post->excerpt_id, $post->excerpt_en),
            'cover_url' => $post->resolvedCoverUrl(),
            'category_name' => $post->category ? $this->pick($lang, $post->category->name_id, $post->category->name_en) : '',
            'category_slug' => $post->category?->slug ?? '',
            'author_name' => $post->author?->name ?? __('landing.blog.editorial_team'),
            'published_date' => $this->formatLocalizedDate($post->published_at ?? $post->created_at, $lang),
            'reading_time_label' => __('landing.blog.reading_time', ['minutes' => $post->reading_time_minutes]),
            'url' => route('platform.blog.show', ['slug' => $post->slug]),
        ];
    }

    /**
     * Format a HelpArticle model into a zero-PHP summary list item.
     *
     * @return array<string, mixed>
     */
    private function formatHelpArticleSummary(HelpArticle $article, string $lang): array
    {
        $categorySlug = $article->category?->slug ?? 'umum';

        return [
            'slug' => $article->slug,
            'title' => $this->pick($lang, $article->title_id, $article->title_en),
            'summary' => $this->pick($lang, $article->summary_id, $article->summary_en),
            'category_name' => $article->category ? $this->pick($lang, $article->category->name_id, $article->category->name_en) : '',
            'category_slug' => $categorySlug,
            'url' => route('platform.help.show', ['categorySlug' => $categorySlug, 'articleSlug' => $article->slug]),
        ];
    }

    /**
     * Build the 3-column Kledo-style Features mega-menu structure.
     *
     * @return array<int, array{heading: string, items: list<array{title: string, desc: string, url: string}>}>
     */
    private function buildMegaMenuFeatures(string $lang): array
    {
        $base = route('platform.features');

        if ($lang === 'en') {
            return [
                [
                    'heading' => __('landing.nav.mega_sales_title'),
                    'items' => [
                        ['title' => 'Sales Quotes & Invoicing', 'desc' => 'Convert quotes to invoices, schedule recurring bills, and track returns.', 'url' => $base.'#penjualan'],
                        ['title' => 'Public /pay BYOG Checkout', 'desc' => 'Direct Midtrans BYOG & manual bank transfer proof verification.', 'url' => $base.'#penjualan'],
                        ['title' => 'Full-Screen POS Cashier', 'desc' => 'Dedicated /pos cashier with shift control and thermal receipt printing.', 'url' => $base.'#pos'],
                    ],
                ],
                [
                    'heading' => __('landing.nav.mega_ops_title'),
                    'items' => [
                        ['title' => 'Purchasing & AP Bills', 'desc' => 'Purchase orders, vendor bills, AP aging, and purchase returns.', 'url' => $base.'#pembelian-stok'],
                        ['title' => 'Multi-Warehouse & Stock Opname', 'desc' => 'Real-time stock cards, branch inventory, and automated COGS adjustment.', 'url' => $base.'#pembelian-stok'],
                    ],
                ],
                [
                    'heading' => __('landing.nav.mega_finance_title'),
                    'items' => [
                        ['title' => 'Double-Entry & Division Tags', 'desc' => 'Auto-provisioned COA, Cash & Bank, and Profit & Loss per business unit.', 'url' => $base.'#akuntansi'],
                        ['title' => 'Staff RBAC & PDF/Excel Export', 'desc' => 'Granular Owner/Admin/Cashier/Finance permissions & instant exports.', 'url' => $base.'#rbac-laporan'],
                    ],
                ],
            ];
        }

        return [
            [
                'heading' => __('landing.nav.mega_sales_title'),
                'items' => [
                    ['title' => 'Penawaran, Invoice & Retur', 'desc' => 'Konversi penawaran jadi tagihan, transaksi berulang otomatis, dan retur penjualan.', 'url' => $base.'#penjualan'],
                    ['title' => 'Portal Bayar /pay BYOG', 'desc' => 'Midtrans milik sendiri (BYOG) & verifikasi bukti transfer/QRIS statis.', 'url' => $base.'#penjualan'],
                    ['title' => 'Kasir POS Layar Penuh', 'desc' => 'Panel /pos khusus kasir, buka/tutup shift, dan cetak struk termal.', 'url' => $base.'#pos'],
                ],
            ],
            [
                'heading' => __('landing.nav.mega_ops_title'),
                'items' => [
                    ['title' => 'Pembelian (PO) & Hutang (AP)', 'desc' => 'Purchase Order, Tagihan Pembelian, AP Aging, hingga Retur Pembelian.', 'url' => $base.'#pembelian-stok'],
                    ['title' => 'Multi-Gudang & Stock Opname', 'desc' => 'Kartu stok real-time per cabang serta penyesuaian opname otomatis ke jurnal.', 'url' => $base.'#pembelian-stok'],
                ],
            ],
            [
                'heading' => __('landing.nav.mega_finance_title'),
                'items' => [
                    ['title' => 'Akuntansi & Tag Divisi', 'desc' => 'Auto COA, Kas & Bank, serta Laporan Laba Rugi terpisah per unit usaha.', 'url' => $base.'#akuntansi'],
                    ['title' => 'RBAC Staf & Ekspor PDF/Excel', 'desc' => 'Hak akses Owner, Admin, Kasir, Keuangan plus cetak dokumen & Excel.', 'url' => $base.'#rbac-laporan'],
                ],
            ],
        ];
    }

    /**
     * Build dropdown solution links for navbar and footer.
     *
     * @return list<array{slug: string, title: string, desc: string, url: string}>
     */
    private function buildSolutionNavItems(string $lang): array
    {
        if ($lang === 'en') {
            return [
                ['slug' => 'retail', 'title' => 'Retail & Wholesale Stores', 'desc' => 'Fast inventory turnover, stock opname, and multi-warehouse control.', 'url' => route('platform.solutions.show', ['slug' => 'retail'])],
                ['slug' => 'multi-unit', 'title' => 'Multi-Unit Properties (Rusunawa)', 'desc' => 'Room rentals, mini-mart, and laundry tracked cleanly via Division Tags.', 'url' => route('platform.solutions.show', ['slug' => 'multi-unit'])],
                ['slug' => 'jasa', 'title' => 'Service & Agency Businesses', 'desc' => 'Quotes, recurring invoicing, /pay links, and AR aging follow-ups.', 'url' => route('platform.solutions.show', ['slug' => 'jasa'])],
                ['slug' => 'kasir-pos', 'title' => 'F&B & Fast POS Outlets', 'desc' => 'Dedicated /pos cashier screen, shift closing, and thermal receipts.', 'url' => route('platform.solutions.show', ['slug' => 'kasir-pos'])],
            ];
        }

        return [
            ['slug' => 'retail', 'title' => 'Toko Retail & Grosir', 'desc' => 'Kontrol stok multi-gudang, pembelian supplier, dan stock opname cepat.', 'url' => route('platform.solutions.show', ['slug' => 'retail'])],
            ['slug' => 'multi-unit', 'title' => 'Bisnis Multi-Unit (Rusunawa)', 'desc' => 'Sewa kamar berulang, warung POS, dan laundry terpisah lewat Tag/Divisi.', 'url' => route('platform.solutions.show', ['slug' => 'multi-unit'])],
            ['slug' => 'jasa', 'title' => 'Perusahaan Jasa & Agensi', 'desc' => 'Penawaran harga, invoice /pay online, dan monitoring piutang (AR Aging).', 'url' => route('platform.solutions.show', ['slug' => 'jasa'])],
            ['slug' => 'kasir-pos', 'title' => 'Outlet F&B & Kasir POS', 'desc' => 'Kasir layar penuh /pos, manajemen shift, dan cetak struk termal.', 'url' => route('platform.solutions.show', ['slug' => 'kasir-pos'])],
        ];
    }

    /**
     * Build the 4 core value-proposition advantage cards for the landing page.
     *
     * @return list<array{eyebrow: string, title: string, description: string}>
     */
    private function buildLandingAdvantages(string $lang): array
    {
        if ($lang === 'en') {
            return [
                [
                    'eyebrow' => '01 / Zero Fund Holding',
                    'title' => '100% Direct Settlement (BYOG)',
                    'description' => 'Connect your own Midtrans account or static bank/QRIS accounts. Customer payments settle directly to you with zero escrow delays.',
                ],
                [
                    'eyebrow' => '02 / Automated Accounting',
                    'title' => 'Instant Double-Entry Journals',
                    'description' => 'Every paid invoice, POS sale, supplier bill, expense, and stock opname posts balanced journals with strict decimal precision.',
                ],
                [
                    'eyebrow' => '03 / Divisional Insights',
                    'title' => 'Multi-Unit Profit & Loss Tags',
                    'description' => 'Filter Profit & Loss statements per division—ideal for separating room rentals, mini-mart, and laundry units inside one company.',
                ],
                [
                    'eyebrow' => '04 / Team Governance',
                    'title' => 'Granular Staff RBAC & Exports',
                    'description' => 'Assign Owner, Admin, Cashier, or Finance roles and export PDF invoices, thermal receipts, and Excel (.xlsx) financial reports.',
                ],
            ];
        }

        return [
            [
                'eyebrow' => '01 / Zero Fund Holding',
                'title' => '100% Dana Langsung ke Rekening Anda',
                'description' => 'Hubungkan akun Midtrans milik sendiri (BYOG) atau rekening bank & QRIS statis. Dana pelanggan langsung masuk tanpa tertahan di platform.',
            ],
            [
                'eyebrow' => '02 / Akuntansi Otomatis',
                'title' => 'Jurnal Double-Entry Real-Time',
                'description' => 'Setiap pelunasan invoice, transaksi kasir POS, tagihan pembelian, biaya, hingga stock opname langsung membentuk jurnal seimbang.',
            ],
            [
                'eyebrow' => '03 / Multi-Divisi',
                'title' => 'Laporan Laba Rugi per Tag/Divisi',
                'description' => 'Pantau profitabilitas masing-masing unit usaha (misal Sewa Kamar, Warung, Laundry) dalam satu perusahaan secara terpisah dan akurat.',
            ],
            [
                'eyebrow' => '04 / Kontrol Tim',
                'title' => 'RBAC Staf & Cetak PDF / Excel',
                'description' => 'Atur izin peran Owner, Admin, Kasir, dan Keuangan sekaligus cetak invoice PDF, struk termal POS, dan ekspor laporan Excel (.xlsx).',
            ],
        ];
    }

    /**
     * Build the 4 onboarding steps for the landing page.
     *
     * @return list<array{step: string, title: string, description: string}>
     */
    private function buildOnboardingSteps(string $lang): array
    {
        if ($lang === 'en') {
            return [
                ['step' => '01', 'title' => 'Self-Register in 2 Minutes', 'description' => 'Sign up at /app/register without a credit card and activate your 14-day full-feature free trial.'],
                ['step' => '02', 'title' => 'Auto-Provisioned Chart of Accounts', 'description' => 'Choose your business type and receive a ready-to-use Chart of Accounts, default cash/bank ledgers, and main branch automatically.'],
                ['step' => '03', 'title' => 'Configure BYOG Payment & Team', 'description' => 'Add your bank accounts, static QRIS, or own Midtrans credentials, then invite Cashiers and Finance staff with role-based permissions.'],
                ['step' => '04', 'title' => 'Transact & Track Live P&L', 'description' => 'Issue /pay invoices, run /pos shifts, manage vendor bills, and export real-time Profit & Loss, Balance Sheet, and AR/AP Aging reports.'],
            ];
        }

        return [
            ['step' => '01', 'title' => 'Daftar Mandiri dalam 2 Menit', 'description' => 'Registrasi langsung di /app/register tanpa kartu kredit dan nikmati Free Trial 14 Hari seluruh fitur inti.'],
            ['step' => '02', 'title' => 'Auto-Provisioning Daftar Akun (COA)', 'description' => 'Pilih jenis usaha Anda dan sistem otomatis menyiapkan struktur COA, akun Kas & Bank, serta cabang utama siap pakai.'],
            ['step' => '03', 'title' => 'Atur Pembayaran BYOG & Staf', 'description' => 'Masukkan rekening bank, QRIS statis, atau kredensial Midtrans mandiri, lalu undang Kasir & Staf Keuangan sesuai RBAC.'],
            ['step' => '04', 'title' => 'Mulai Transaksi & Pantau Laba Rugi', 'description' => 'Kirim link tagihan /pay, buka shift kasir /pos, catat pembelian, dan ekspor laporan Laba Rugi, Neraca, serta AR/AP Aging kapan saja.'],
        ];
    }

    /**
     * Build interactive Alpine.js showcase tabs paired with CMS media slots.
     *
     * @param  array<string, array<string, mixed>>  $media
     * @return list<array<string, mixed>>
     */
    private function buildFeatureShowcaseTabs(string $lang, array $media): array
    {
        if ($lang === 'en') {
            return [
                [
                    'id' => 'invoicing',
                    'label' => 'Sales & /pay BYOG',
                    'title' => 'Professional Quotes, Recurring Invoices & Public /pay Links',
                    'description' => 'Send quotes, convert them into invoices in one click, automate monthly recurring billing, and let customers pay via your own Midtrans gateway or manual transfer proof.',
                    'bullets' => [
                        'Public /pay checkout portal with zero platform fund holding',
                        'Automated recurring billing schedules & WhatsApp reminders',
                        'Sales returns & AR Aging overdue monitoring',
                    ],
                    'media' => $media['feature_invoicing'],
                ],
                [
                    'id' => 'pos',
                    'label' => 'POS Cashier',
                    'title' => 'Dedicated Full-Screen /pos Cashier with Shift Closing',
                    'description' => 'Serve walk-in customers fast on a focused cashier interface with cash or direct Midtrans payment, shift reconciliation, and 58mm/80mm thermal receipt printing.',
                    'bullets' => [
                        'Open & close cashier shifts with expected vs actual cash variance',
                        'Automatic stock deduction and instant revenue + COGS journal',
                        'Default division tag assignment for retail counters or mini-marts',
                    ],
                    'media' => $media['feature_pos'],
                ],
                [
                    'id' => 'purchasing',
                    'label' => 'Purchasing & Inventory',
                    'title' => 'End-to-End Purchasing, Multi-Warehouse & Stock Opname',
                    'description' => 'Control supplier purchase orders, convert to AP bills, monitor AP aging, process purchase returns, and reconcile physical warehouse counts via stock opname.',
                    'bullets' => [
                        'Purchase Order -> Purchase Bill -> Payment & Purchase Return workflow',
                        'Multi-warehouse stock cards with strict decimal quantities',
                        'Stock Opname auto-posting inventory variance journals',
                    ],
                    'media' => $media['feature_purchasing_inventory'],
                ],
                [
                    'id' => 'accounting',
                    'label' => 'Accounting & Reports',
                    'title' => 'Real-Time Double-Entry Accounting, Cash & Bank, and Division P&L',
                    'description' => 'Track cash & bank transfers, operational expenses, divisional Profit & Loss by Tag, Balance Sheet, Trial Balance, and one-click PDF/Excel (.xlsx) exports.',
                    'bullets' => [
                        'Filter Profit & Loss by Division Tag (e.g. Rooms, Mini-Mart, Laundry)',
                        'Cash & Bank balance cards with internal transfer journaling',
                        'Ready-to-audit PDF & native Excel (.xlsx) financial exports',
                    ],
                    'media' => $media['feature_accounting_tags'],
                ],
            ];
        }

        return [
            [
                'id' => 'invoicing',
                'label' => 'Penjualan & /pay BYOG',
                'title' => 'Penawaran, Tagihan Berulang & Portal Bayar Publik /pay',
                'description' => 'Buat penawaran harga, konversi jadi invoice sekali klik, jadwalkan tagihan bulanan otomatis, dan terima pembayaran langsung lewat Midtrans BYOG atau transfer manual.',
                'bullets' => [
                    'Portal bayar publik /pay dengan 100% dana langsung ke rekening tenant',
                    'Jadwal transaksi berulang otomatis & pengingat WhatsApp Fonnte',
                    'Retur penjualan & pemantauan umur piutang (AR Aging)',
                ],
                'media' => $media['feature_invoicing'],
            ],
            [
                'id' => 'pos',
                'label' => 'Kasir POS',
                'title' => 'Aplikasi Kasir Layar Penuh /pos & Manajemen Shift',
                'description' => 'Layani transaksi cepat dengan antarmuka kasir khusus, pembayaran tunai maupun Midtrans, rekap buka/tutup shift kasir, dan cetak struk termal 58mm/80mm.',
                'bullets' => [
                    'Rekonsiliasi kas buka/tutup shift beserta selisih kas aktual',
                    'Pemotongan stok otomatis serta jurnal pendapatan & HPP instan',
                    'Otomatis terhubung dengan Tag Divisi (contoh: Warung / Outlet)',
                ],
                'media' => $media['feature_pos'],
            ],
            [
                'id' => 'purchasing',
                'label' => 'Pembelian & Stok',
                'title' => 'Pembelian (AP), Multi-Gudang & Stock Opname Terintegrasi',
                'description' => 'Kelola Purchase Order ke supplier, tagihan pembelian, umur hutang (AP Aging), retur pembelian, hingga penyesuaian stok fisik (Stock Opname) yang langsung menjurnal selisih.',
                'bullets' => [
                    'Alur lengkap PO -> Tagihan Pembelian -> Pembayaran & Retur Pembelian',
                    'Kartu stok multi-cabang/gudang berpresisi desimal tinggi',
                    'Stock Opname otomatis membentuk jurnal penyesuaian persediaan',
                ],
                'media' => $media['feature_purchasing_inventory'],
            ],
            [
                'id' => 'accounting',
                'label' => 'Akuntansi & Laporan',
                'title' => 'Pembukuan Double-Entry, Kas & Bank, dan Laba Rugi per Divisi',
                'description' => 'Pantau saldo Kas & Bank, transfer antar kas, biaya operasional, Laporan Laba Rugi terfilter per Tag/Divisi, Neraca, serta ekspor PDF & Excel (.xlsx).',
                'bullets' => [
                    'Filter Laba Rugi per Tag/Divisi (misal Sewa Kamar, Warung, Laundry)',
                    'Ringkasan Kas & Bank beserta pencatatan transfer & terima/kirim uang',
                    'Ekspor laporan keuangan siap cetak ke PDF & Excel (.xlsx)',
                ],
                'media' => $media['feature_accounting_tags'],
            ],
        ];
    }

    /**
     * Build detailed /fitur page sections covering all Stage 1-5 capabilities.
     *
     * @param  array<string, array<string, mixed>>  $media
     * @return list<array<string, mixed>>
     */
    private function buildFeatureDetailSections(string $lang, array $media): array
    {
        if ($lang === 'en') {
            return [
                [
                    'id' => 'penjualan',
                    'eyebrow' => 'Sales & Public Checkout',
                    'title' => 'Sales Quotes, Recurring Invoices, Returns & Public /pay Portal',
                    'description' => 'Manage the entire order-to-cash cycle cleanly. Create quotes, convert approved quotes to invoices, automate monthly recurring bills, handle sales returns, and share public /pay links backed by BYOG Midtrans or manual bank/QRIS verification.',
                    'highlights' => [
                        'One-click Quote -> Sales Invoice conversion with PDF download',
                        'Automated recurring billing for rentals, memberships, and retainers',
                        'Public /pay checkout (Midtrans Snap/Core API BYOG + manual proof upload)',
                        'Sales Return workflow reversing stock and revenue journals cleanly',
                    ],
                    'media' => $media['feature_invoicing'],
                ],
                [
                    'id' => 'pos',
                    'eyebrow' => 'Point of Sale',
                    'title' => 'Dedicated Full-Screen /pos Cashier & Shift Control',
                    'description' => 'Built specifically for speed at the counter. Cashiers open shifts, ring up items with instant stock checks, accept cash or Midtrans payments, print thermal receipts, and close shifts with variance auditing.',
                    'highlights' => [
                        'Clean distraction-free /pos screen with keyboard-friendly cart',
                        'Thermal receipt print view ready for 58mm and 80mm printers',
                        'Automatic shift cash summary and real-time revenue + COGS posting',
                    ],
                    'media' => $media['feature_pos'],
                ],
                [
                    'id' => 'pembelian-stok',
                    'eyebrow' => 'Purchasing & Warehouse',
                    'title' => 'Purchase Orders, AP Bills, Stock Opname & Returns',
                    'description' => 'Keep procurement and inventory synchronized. Record Purchase Orders, convert to supplier Purchase Bills, monitor AP Aging payables, execute Purchase Returns, and run Stock Opname audits per branch.',
                    'highlights' => [
                        'Full PO -> Bill -> Partial/Full Payment -> Purchase Return lifecycle',
                        'Multi-warehouse inventory tracking with movement audit trail',
                        'Stock Opname automatically adjusting stock & posting variance journals',
                    ],
                    'media' => $media['feature_purchasing_inventory'],
                ],
                [
                    'id' => 'akuntansi',
                    'eyebrow' => 'Accounting & Cash Flow',
                    'title' => 'Auto-Provisioned COA, Cash & Bank, AR/AP Aging & Division Tags',
                    'description' => 'Double-entry accounting runs behind every operational action. Get a business-ready Chart of Accounts upon signup, manage Cash & Bank accounts, track AR/AP Aging, and isolate Profit & Loss per Division Tag.',
                    'highlights' => [
                        'Auto-provisioned Chart of Accounts tailored to business type',
                        'Divisional Profit & Loss filtering via Tags (multi-unit visibility)',
                        'Cash & Bank balances, transfers, Balance Sheet, and Trial Balance',
                    ],
                    'media' => $media['feature_accounting_tags'],
                ],
                [
                    'id' => 'rbac-laporan',
                    'eyebrow' => 'Governance & Reporting',
                    'title' => 'Staff RBAC Permissions, Document PDFs & Excel Exports',
                    'description' => 'Empower your entire team safely without exposing sensitive financial controls. Invite staff as Owner, Admin, Cashier, or Finance, and generate audit-ready PDF documents and Excel (.xlsx) financial reports.',
                    'highlights' => [
                        '4 distinct company roles (Owner, Admin, Cashier, Finance)',
                        'Printable PDFs for Invoices, Quotes, POs, Bills, and POS Receipts',
                        'Native Excel (.xlsx) and PDF exports for P&L, Balance Sheet, and Aging',
                    ],
                    'media' => $media['feature_rbac_reports'],
                ],
            ];
        }

        return [
            [
                'id' => 'penjualan',
                'eyebrow' => 'Penjualan & Portal Bayar',
                'title' => 'Penawaran, Tagihan Berulang, Retur & Portal /pay BYOG',
                'description' => 'Kelola siklus penjualan dari awal sampai dana diterima. Kirim penawaran harga, konversi sekali klik menjadi invoice, jadwalkan tagihan berulang bulanan, catat retur penjualan, dan bagikan tautan bayar publik /pay dengan Midtrans BYOG atau transfer manual.',
                'highlights' => [
                    'Konversi Penawaran -> Tagihan Penjualan lengkap dengan PDF siap kirim',
                    'Tagihan berulang otomatis untuk sewa kamar, retainer, dan langganan',
                    'Portal bayar publik /pay (Midtrans BYOG mandiri + verifikasi transfer/QRIS)',
                    'Retur penjualan otomatis membalikkan stok dan jurnal akuntansi',
                ],
                'media' => $media['feature_invoicing'],
            ],
            [
                'id' => 'pos',
                'eyebrow' => 'Kasir POS',
                'title' => 'Kasir Layar Penuh /pos, Shift Kasir & Struk Termal',
                'description' => 'Dirancang khusus untuk kecepatan pelayanan di meja kasir. Buka shift, pilih produk, terima pembayaran tunai maupun Midtrans, cetak struk termal 58mm/80mm, dan tutup shift lengkap dengan audit selisih kas.',
                'highlights' => [
                    'Antarmuka /pos layar penuh bebas distraksi untuk transaksi cepat',
                    'Cetak struk termal siap pakai untuk printer 58mm & 80mm',
                    'Rekap kas buka/tutup shift serta jurnal penjualan & HPP otomatis',
                ],
                'media' => $media['feature_pos'],
            ],
            [
                'id' => 'pembelian-stok',
                'eyebrow' => 'Pembelian & Inventori',
                'title' => 'Purchase Order, Tagihan Hutang (AP), Stock Opname & Retur',
                'description' => 'Jaga keteraturan pembelian supplier dan akurasi stok gudang. Catat Purchase Order, konversi menjadi Tagihan Pembelian, pantau AP Aging, proses Retur Pembelian, dan lakukan Stock Opname berkala per cabang.',
                'highlights' => [
                    'Alur lengkap PO -> Tagihan Pembelian -> Pembayaran & Retur Pembelian',
                    'Kartu stok multi-gudang/cabang dengan riwayat mutasi lengkap',
                    'Stock Opname otomatis menyesuaikan stok & menjurnal selisih persediaan',
                ],
                'media' => $media['feature_purchasing_inventory'],
            ],
            [
                'id' => 'akuntansi',
                'eyebrow' => 'Akuntansi & Arus Kas',
                'title' => 'Auto-Provisioning COA, Kas & Bank, AR/AP Aging & Tag Divisi',
                'description' => 'Pembukuan double-entry berjalan otomatis di balik setiap transaksi operasional. Dapatkan Daftar Akun (COA) siap pakai saat daftar, pantau saldo Kas & Bank, kelola AR/AP Aging, dan analisis Laba Rugi per Tag/Divisi.',
                'highlights' => [
                    'Auto-Provisioning Daftar Akun (COA) sesuai bidang usaha saat registrasi',
                    'Laporan Laba Rugi terpisah per Tag/Divisi untuk bisnis multi-unit',
                    'Kas & Bank, transfer antar rekening, Neraca, dan Neraca Saldo real-time',
                ],
                'media' => $media['feature_accounting_tags'],
            ],
            [
                'id' => 'rbac-laporan',
                'eyebrow' => 'Kontrol Tim & Ekspor',
                'title' => 'RBAC Staf, Cetak Dokumen PDF & Ekspor Laporan Excel (.xlsx)',
                'description' => 'Delegasikan pekerjaan harian kepada tim dengan aman tanpa membuka data sensitif ke semua orang. Atur peran Owner, Admin, Kasir, dan Keuangan serta unduh dokumen PDF maupun laporan Excel kapan saja.',
                'highlights' => [
                    '4 peran terstruktur (Owner, Admin, Kasir, Keuangan) dengan batas akses jelas',
                    'Cetak PDF Invoice, Penawaran, PO, Tagihan Pembelian, dan Struk POS',
                    'Ekspor Excel (.xlsx) & PDF untuk Laba Rugi, Neraca, dan AR/AP Aging',
                ],
                'media' => $media['feature_rbac_reports'],
            ],
        ];
    }

    /**
     * Build the 4 industry solution records including the signature Rusunawa Multi-Unit case study.
     *
     * @param  array<string, array<string, mixed>>  $media
     * @return array<string, array<string, mixed>>
     */
    private function buildIndustrySolutionsCatalog(string $lang, array $media): array
    {
        if ($lang === 'en') {
            return [
                'retail' => [
                    'slug' => 'retail',
                    'badge' => 'Retail & Wholesale',
                    'title' => 'Retail Stores, Mini-Marts & Distributors',
                    'subtitle' => 'Synchronize supplier purchases, warehouse stock, POS sales, and COGS automatically.',
                    'summary' => 'Eliminate stock discrepancies and slow month-end reconciliations with real-time stock cards, Stock Opname, and automated COGS posting.',
                    'challenges' => [
                        'Stock counts differ between physical shelves and spreadsheets.',
                        'Supplier payables (AP) and purchase returns are difficult to reconcile.',
                        'Profit margins are unclear because COGS is estimated manually.',
                    ],
                    'workflows' => [
                        'Create Purchase Orders and convert delivered goods into AP Bills with stock auto-increment.',
                        'Sell via /pos or wholesale invoices with instant FIFO/average COGS journal entries.',
                        'Run scheduled Stock Opname to post variance adjustments directly into Accounting.',
                    ],
                    'modules' => ['POS Cashier', 'Multi-Warehouse Inventory & Stock Opname', 'Purchasing (PO/AP) & Returns', 'Double-Entry Accounting'],
                    'media' => $media['solution_retail'],
                    'url' => route('platform.solutions.show', ['slug' => 'retail']),
                ],
                'multi-unit' => [
                    'slug' => 'multi-unit',
                    'badge' => 'Featured Case: Rusunawa & Multi-Unit',
                    'title' => 'Multi-Unit Properties (Room Rentals + Mini-Mart + Laundry)',
                    'subtitle' => 'Operate Room Rentals, Warung POS, and Laundry inside one company with clean Profit & Loss per Division Tag.',
                    'summary' => 'Built directly from real Rusunawa multi-unit operations: automate monthly room rent bills via Recurring Invoices, run the lobby mini-mart on /pos, track laundry orders, and isolate each division\'s P&L instantly.',
                    'challenges' => [
                        'Revenue and expenses from Room Rentals, Mini-Mart, and Laundry mix together in one bank account.',
                        'Manually invoicing dozens or hundreds of tenants every month causes late collections.',
                        'Managers need separate monthly Profit & Loss statements per unit without paying for 3 separate accounts.',
                    ],
                    'workflows' => [
                        'Tag every transaction with Division Tags: "Sewa Kamar", "Warung POS", and "Laundry".',
                        'Schedule monthly room rental bills using Recurring Invoices + public /pay links (BYOG Midtrans or manual transfer).',
                        'Assign the default Warung tag to /pos cashier shifts and open the Financial Report filtered by Tag for instant divisional P&L.',
                    ],
                    'modules' => ['Recurring Invoices & /pay BYOG', 'Division Tags & Divisional P&L', 'POS Cashier (Warung)', 'Cash & Bank + AR Aging'],
                    'media' => $media['solution_multi_unit'],
                    'url' => route('platform.solutions.show', ['slug' => 'multi-unit']),
                ],
                'jasa' => [
                    'slug' => 'jasa',
                    'badge' => 'Services & Agencies',
                    'title' => 'Consultancies, Contractors & Service Firms',
                    'subtitle' => 'Turn proposals into paid invoices faster with /pay checkout and AR Aging tracking.',
                    'summary' => 'Send clean PDF Sales Quotes, convert accepted proposals into invoices, collect payments directly into your company bank account, and follow up overdue receivables.',
                    'challenges' => [
                        'Proposals and invoices live in disconnected Word/Excel files.',
                        'Clients forget payment dates and bank transfer proofs get lost in chat threads.',
                        'Project profitability is hard to measure against operational expenses.',
                    ],
                    'workflows' => [
                        'Send branded Sales Quotes and convert them into Sales Invoices upon client approval.',
                        'Share /pay checkout links so clients pay via VA/QRIS (BYOG Midtrans) or upload manual transfer proofs.',
                        'Tag project expenses and invoices to track per-project Profit & Loss and AR Aging.',
                    ],
                    'modules' => ['Sales Quotes & PDF Invoicing', 'Public /pay BYOG & Manual Proof', 'AR Aging & WhatsApp Reminders', 'Expenses & Divisional P&L'],
                    'media' => $media['solution_service'],
                    'url' => route('platform.solutions.show', ['slug' => 'jasa']),
                ],
                'kasir-pos' => [
                    'slug' => 'kasir-pos',
                    'badge' => 'F&B & Fast Counters',
                    'title' => 'Cafes, Quick-Service F&B & Counter Outlets',
                    'subtitle' => 'Serve queues quickly on /pos with strict cashier shift accountability.',
                    'summary' => 'Equip counter staff with a focused Cashier RBAC role, full-screen /pos checkout, thermal receipt printing, and automatic end-of-day accounting.',
                    'challenges' => [
                        'Cashier shift discrepancies at closing time go untracked.',
                        'Owners have to re-enter daily POS sales totals into accounting software manually.',
                        'Cashiers accidentally gain access to sensitive owner financial reports.',
                    ],
                    'workflows' => [
                        'Assign staff the Cashier RBAC role so they only access /pos and shift workflows.',
                        'Open shifts with starting cash, print thermal receipts for every order, and record closing cash.',
                        'Every paid POS order updates Cash & Bank, inventory stock, and Profit & Loss automatically.',
                    ],
                    'modules' => ['Dedicated /pos Cashier', 'Shift Open/Close Reconciliation', 'Thermal Receipt Print', 'Cashier RBAC & Auto Journals'],
                    'media' => $media['solution_fnb_pos'],
                    'url' => route('platform.solutions.show', ['slug' => 'kasir-pos']),
                ],
            ];
        }

        return [
            'retail' => [
                'slug' => 'retail',
                'badge' => 'Retail & Grosir',
                'title' => 'Toko Retail, Minimarket & Distributor',
                'subtitle' => 'Sinkronkan pembelian supplier, stok multi-gudang, penjualan kasir, dan HPP otomatis.',
                'summary' => 'Hapus selisih stok dan rekap tutup buku yang lambat berkat kartu stok real-time, Stock Opname, dan jurnal HPP otomatis.',
                'challenges' => [
                    'Jumlah stok di rak fisik sering berbeda dengan catatan spreadsheet.',
                    'Tagihan hutang supplier (AP) dan retur pembelian sulit dicocokkan.',
                    'Margin keuntungan tidak akurat karena HPP masih dihitung perkiraan manual.',
                ],
                'workflows' => [
                    'Buat Purchase Order ke supplier dan konversi menjadi Tagihan Pembelian yang otomatis menambah stok.',
                    'Jual barang lewat kasir /pos maupun invoice grosir dengan jurnal pendapatan dan HPP otomatis.',
                    'Lakukan Stock Opname berkala agar selisih stok langsung terjurnal rapi ke Akuntansi.',
                ],
                'modules' => ['Kasir POS', 'Inventori Multi-Gudang & Stock Opname', 'Pembelian (PO/AP) & Retur', 'Akuntansi Double-Entry'],
                'media' => $media['solution_retail'],
                'url' => route('platform.solutions.show', ['slug' => 'retail']),
            ],
            'multi-unit' => [
                'slug' => 'multi-unit',
                'badge' => 'Studi Kasus Nyata: Rusunawa & Multi-Unit',
                'title' => 'Bisnis Properti Multi-Unit (Sewa Kamar + Warung + Laundry)',
                'subtitle' => 'Kelola Sewa Kamar, Warung POS, dan Laundry dalam satu perusahaan dengan Laporan Laba Rugi terpisah per Tag/Divisi.',
                'summary' => 'Terbukti untuk operasional nyata seperti Rusunawa: terbitkan tagihan sewa kamar bulanan otomatis lewat Transaksi Berulang, jalankan kasir Warung di /pos, catat jasa Laundry, dan pantau Laba Rugi tiap unit secara instan.',
                'challenges' => [
                    'Pemasukan dan biaya Sewa Kamar, Warung, serta Laundry tercampur dalam satu pembukuan.',
                    'Menagih puluhan hingga ratusan penghuni setiap bulan secara manual rawan terlewat.',
                    'Pengelola butuh laporan Laba Rugi terpisah per unit usaha tanpa harus berlangganan 3 akun berbeda.',
                ],
                'workflows' => [
                    'Gunakan Tag/Divisi pada setiap transaksi: "Sewa Kamar", "Warung POS", dan "Laundry".',
                    'Aktifkan Transaksi Berulang untuk tagihan sewa bulanan lengkap dengan tautan bayar publik /pay (Midtrans BYOG atau transfer manual).',
                    'Set Tag default Warung pada kasir /pos lalu filter Laporan Laba Rugi per Tag untuk melihat profitabilitas tiap divisi secara real-time.',
                ],
                'modules' => ['Transaksi Berulang & Portal /pay BYOG', 'Tag/Divisi & Laba Rugi per Unit', 'Kasir POS (Warung)', 'Kas & Bank + AR Aging'],
                'media' => $media['solution_multi_unit'],
                'url' => route('platform.solutions.show', ['slug' => 'multi-unit']),
            ],
            'jasa' => [
                'slug' => 'jasa',
                'badge' => 'Perusahaan Jasa & Agensi',
                'title' => 'Konsultan, Kontraktor & Perusahaan Jasa Profesional',
                'subtitle' => 'Ubah penawaran harga menjadi pembayaran lunas lebih cepat lewat portal /pay dan AR Aging.',
                'summary' => 'Kirim Penawaran PDF profesional, konversi jadi invoice sekali klik, terima dana langsung ke rekening perusahaan Anda, dan pantau piutang jatuh tempo.',
                'challenges' => [
                    'Penawaran dan invoice tercecer di file Word/Excel terpisah.',
                    'Klien lupa jatuh tempo dan bukti transfer bank tenggelam di grup chat.',
                    'Sulit mengetahui profit bersih tiap proyek setelah dipotong biaya operasional.',
                ],
                'workflows' => [
                    'Buat Penawaran Penjualan PDF lalu konversi langsung menjadi Tagihan saat disetujui klien.',
                    'Kirim tautan /pay agar klien bisa bayar via VA/QRIS (Midtrans BYOG) atau unggah bukti transfer manual.',
                    'Gunakan Tag proyek pada invoice & biaya untuk melihat Laba Rugi per proyek dan umur piutang (AR Aging).',
                ],
                'modules' => ['Penawaran & Invoice PDF', 'Portal /pay BYOG & Verifikasi Manual', 'AR Aging & Pengingat WhatsApp', 'Biaya & Laba Rugi per Proyek'],
                'media' => $media['solution_service'],
                'url' => route('platform.solutions.show', ['slug' => 'jasa']),
            ],
            'kasir-pos' => [
                'slug' => 'kasir-pos',
                'badge' => 'F&B & Outlet Kasir Cepat',
                'title' => 'Kafe, Kedai F&B & Outlet Layanan Cepat',
                'subtitle' => 'Layani antrean pelanggan dengan cepat di /pos lengkap dengan akuntabilitas shift kasir.',
                'summary' => 'Berikan akses peran Kasir (RBAC) yang fokus ke layar /pos, cetak struk termal instan, dan tutup shift harian langsung masuk pembukuan.',
                'challenges' => [
                    'Selisih uang laci saat pergantian shift kasir sulit dilacak.',
                    'Pemilik harus memindahkan rekap omzet kasir ke software akuntansi secara manual tiap malam.',
                    'Staf kasir berisiko melihat laporan keuangan sensitif milik pemilik usaha.',
                ],
                'workflows' => [
                    'Berikan akun staf peran Kasir (RBAC) agar akses terbatas ke layar /pos dan shift.',
                    'Buka shift dengan modal awal, cetak struk termal tiap transaksi, dan audit kas aktual saat tutup shift.',
                    'Setiap transaksi lunas otomatis memperbarui Kas & Bank, stok barang, dan Laporan Laba Rugi.',
                ],
                'modules' => ['Kasir Layar Penuh /pos', 'Rekonsiliasi Buka/Tutup Shift', 'Cetak Struk Termal 58mm/80mm', 'RBAC Kasir & Jurnal Otomatis'],
                'media' => $media['solution_fnb_pos'],
                'url' => route('platform.solutions.show', ['slug' => 'kasir-pos']),
            ],
        ];
    }

    /**
     * Build the feature comparison matrix rows for /harga.
     *
     * @return list<array{label: string, starter: string, pro: string, elite: string}>
     */
    private function buildPricingMatrixRows(string $lang): array
    {
        $yes = $lang === 'en' ? 'Included' : 'Termasuk';
        $addon = 'Add-On';

        if ($lang === 'en') {
            return [
                ['label' => 'Sales Quotes, Invoices & Recurring Billing', 'starter' => $yes, 'pro' => $yes, 'elite' => $yes],
                ['label' => 'Public /pay Checkout (BYOG Midtrans & Manual Transfer)', 'starter' => $yes, 'pro' => $yes, 'elite' => $yes],
                ['label' => 'PDF Printing (Invoice, Quote, PO, Bill) & Contacts CRM', 'starter' => $yes, 'pro' => $yes, 'elite' => $yes],
                ['label' => 'Staff RBAC Roles (Owner, Admin, Cashier, Finance)', 'starter' => $yes, 'pro' => $yes, 'elite' => $yes],
                ['label' => 'Double-Entry Accounting, Cash & Bank, AR/AP Aging & Division P&L', 'starter' => $addon, 'pro' => $yes, 'elite' => $yes],
                ['label' => 'Excel (.xlsx) & PDF Financial Report Exports', 'starter' => $addon, 'pro' => $yes, 'elite' => $yes],
                ['label' => 'Multi-Warehouse Inventory, Purchasing (PO/AP), Stock Opname & Returns', 'starter' => $addon, 'pro' => $yes, 'elite' => $yes],
                ['label' => 'Dedicated Full-Screen /pos Cashier, Shifts & Thermal Receipts', 'starter' => $addon, 'pro' => $addon, 'elite' => $yes],
            ];
        }

        return [
            ['label' => 'Penawaran, Invoice & Transaksi Berulang', 'starter' => $yes, 'pro' => $yes, 'elite' => $yes],
            ['label' => 'Portal Bayar /pay (Midtrans BYOG & Transfer Manual/QRIS)', 'starter' => $yes, 'pro' => $yes, 'elite' => $yes],
            ['label' => 'Cetak PDF Dokumen & Manajemen Kontak Pelanggan/Vendor', 'starter' => $yes, 'pro' => $yes, 'elite' => $yes],
            ['label' => 'RBAC Staf (Owner, Admin, Kasir, Keuangan)', 'starter' => $yes, 'pro' => $yes, 'elite' => $yes],
            ['label' => 'Akuntansi Double-Entry, Kas & Bank, AR/AP Aging & Laba Rugi Divisi', 'starter' => $addon, 'pro' => $yes, 'elite' => $yes],
            ['label' => 'Ekspor Laporan Keuangan ke Excel (.xlsx) & PDF', 'starter' => $addon, 'pro' => $yes, 'elite' => $yes],
            ['label' => 'Stok Multi-Gudang, Pembelian (PO/AP), Stock Opname & Retur', 'starter' => $addon, 'pro' => $yes, 'elite' => $yes],
            ['label' => 'Kasir POS Layar Penuh /pos, Shift Kasir & Cetak Struk Termal', 'starter' => $addon, 'pro' => $addon, 'elite' => $yes],
        ];
    }

    /**
     * Canonical fallback definitions for all 12 system media slots.
     *
     * @return array<string, array<string, string>>
     */
    private function defaultMediaSlotDefinitions(): array
    {
        return [
            'hero_dashboard' => [
                'page_group' => 'landing',
                'title_id' => 'Preview Dashboard Keuangan & Arus Kas',
                'title_en' => 'Financial Dashboard & Cash Flow Preview',
                'upload_instruction_id' => 'Unggah screenshot tampilan Dashboard /app (grafik Arus Kas, ringkasan Penjualan, & Tagihan Jatuh Tempo) dengan latar bersih.',
                'upload_instruction_en' => 'Upload a crisp screenshot of the /app Dashboard (Cash Flow chart, Sales overview, and Upcoming Bills).',
                'recommended_size' => '1440x900 px',
                'aspect_ratio' => '16:10',
            ],
            'workflow_onboarding' => [
                'page_group' => 'landing',
                'title_id' => 'Ilustrasi Alur Registrasi & Auto-Provisioning COA',
                'title_en' => 'Self-Service Onboarding & Auto-COA Illustration',
                'upload_instruction_id' => 'Unggah tangkapan layar Checklist Onboarding & registrasi perusahaan baru dengan struktur COA otomatis.',
                'upload_instruction_en' => 'Upload a screenshot showing the Onboarding Checklist and automated Chart of Accounts setup.',
                'recommended_size' => '1200x750 px',
                'aspect_ratio' => '16:10',
            ],
            'feature_invoicing' => [
                'page_group' => 'features',
                'title_id' => 'Screenshot Penjualan & Portal Bayar Publik /pay',
                'title_en' => 'Sales Invoicing & Public /pay Checkout Screenshot',
                'upload_instruction_id' => 'Unggah screenshot halaman Tagihan Penjualan atau portal pembayaran publik /pay dengan pilihan Midtrans BYOG & Transfer Manual.',
                'upload_instruction_en' => 'Upload a screenshot of Sales Invoicing or the public /pay portal showing BYOG Midtrans & Manual Transfer options.',
                'recommended_size' => '1280x800 px',
                'aspect_ratio' => '16:10',
            ],
            'feature_pos' => [
                'page_group' => 'features',
                'title_id' => 'Screenshot Layar Kasir POS (/pos) & Struk Termal',
                'title_en' => 'Full-Screen POS Cashier (/pos) & Thermal Receipt',
                'upload_instruction_id' => 'Unggah screenshot tampilan Kasir POS layar penuh (/pos) beserta keranjang belanja dan preview cetak struk termal.',
                'upload_instruction_en' => 'Upload a screenshot of the dedicated /pos cashier interface with cart and thermal receipt preview.',
                'recommended_size' => '1280x800 px',
                'aspect_ratio' => '16:10',
            ],
            'feature_purchasing_inventory' => [
                'page_group' => 'features',
                'title_id' => 'Screenshot Pembelian (AP) & Stock Opname Gudang',
                'title_en' => 'Purchasing (AP) & Warehouse Stock Opname Screenshot',
                'upload_instruction_id' => 'Unggah screenshot daftar Tagihan Pembelian (AP) atau halaman Stock Opname persediaan multi-gudang.',
                'upload_instruction_en' => 'Upload a screenshot of Purchase Bills (AP) or multi-warehouse Stock Opname adjustments.',
                'recommended_size' => '1280x800 px',
                'aspect_ratio' => '16:10',
            ],
            'feature_accounting_tags' => [
                'page_group' => 'features',
                'title_id' => 'Screenshot Laporan Laba Rugi Multi-Divisi & Kas Bank',
                'title_en' => 'Divisional Profit & Loss & Cash/Bank Report',
                'upload_instruction_id' => 'Unggah screenshot Laporan Laba Rugi dengan filter Tag/Divisi atau halaman ringkasan Kas & Bank.',
                'upload_instruction_en' => 'Upload a screenshot of the Profit & Loss report filtered by Division Tag or the Cash & Bank summary.',
                'recommended_size' => '1280x800 px',
                'aspect_ratio' => '16:10',
            ],
            'feature_rbac_reports' => [
                'page_group' => 'features',
                'title_id' => 'Screenshot Manajemen Staf RBAC & Ekspor Laporan',
                'title_en' => 'Staff RBAC Roles & PDF/Excel Export Preview',
                'upload_instruction_id' => 'Unggah screenshot halaman Manajemen Staf (Owner, Admin, Kasir, Keuangan) atau preview ekspor PDF/Excel.',
                'upload_instruction_en' => 'Upload a screenshot of Staff RBAC management or exported PDF/Excel financial reports.',
                'recommended_size' => '1280x800 px',
                'aspect_ratio' => '16:10',
            ],
            'solution_retail' => [
                'page_group' => 'solutions',
                'title_id' => 'Visual Solusi Toko Retail & Grosir',
                'title_en' => 'Retail & Wholesale Solution Visual',
                'upload_instruction_id' => 'Unggah foto operasional toko retail/gudang atau mockup stok barang multi-cabang yang bersih.',
                'upload_instruction_en' => 'Upload a clean visual of retail store operations or a multi-branch inventory mockup.',
                'recommended_size' => '1200x750 px',
                'aspect_ratio' => '16:10',
            ],
            'solution_multi_unit' => [
                'page_group' => 'solutions',
                'title_id' => 'Visual Solusi Multi-Unit (Rusunawa: Sewa + Warung + Laundry)',
                'title_en' => 'Multi-Unit Solution Visual (Rentals + Mini-Mart + Laundry)',
                'upload_instruction_id' => 'Unggah visual operasional properti multi-unit (Rusunawa/Kost + Warung + Laundry) atau grafik Laba Rugi per Tag Divisi.',
                'upload_instruction_en' => 'Upload a multi-unit property showcase or divisional P&L breakdown graphic.',
                'recommended_size' => '1200x750 px',
                'aspect_ratio' => '16:10',
            ],
            'solution_service' => [
                'page_group' => 'solutions',
                'title_id' => 'Visual Solusi Perusahaan Jasa & Agensi',
                'title_en' => 'Service & Agency Solution Visual',
                'upload_instruction_id' => 'Unggah visual tim jasa/konsultan atau contoh invoice PDF & halaman bayar /pay untuk klien.',
                'upload_instruction_en' => 'Upload a visual of a service business team or a branded PDF invoice & /pay checkout preview.',
                'recommended_size' => '1200x750 px',
                'aspect_ratio' => '16:10',
            ],
            'solution_fnb_pos' => [
                'page_group' => 'solutions',
                'title_id' => 'Visual Solusi Outlet F&B & Kasir POS',
                'title_en' => 'F&B & Fast POS Outlet Visual',
                'upload_instruction_id' => 'Unggah foto meja kasir kafe/F&B menggunakan tablet/desktop /pos dengan printer struk termal.',
                'upload_instruction_en' => 'Upload a photo of a cafe/F&B counter running /pos with a thermal receipt printer.',
                'recommended_size' => '1200x750 px',
                'aspect_ratio' => '16:10',
            ],
            'about_showcase' => [
                'page_group' => 'about',
                'title_id' => 'Visual Tim & Arsitektur Zero Fund Holding',
                'title_en' => 'Team & Zero Fund Holding Architecture Showcase',
                'upload_instruction_id' => 'Unggah foto tim produk, ruang kerja, atau diagram arsitektur keamanan BYOG Zero Fund Holding.',
                'upload_instruction_en' => 'Upload a team photo, workspace image, or BYOG Zero Fund Holding architecture visual.',
                'recommended_size' => '1280x720 px',
                'aspect_ratio' => '16:9',
            ],
        ];
    }

    /**
     * Normalize requested locale strictly to 'id' or 'en'.
     */
    private function normalizeLocale(string $locale): string
    {
        return $locale === 'en' ? 'en' : 'id';
    }

    /**
     * Select localized text with graceful fallback to the alternate language when empty.
     */
    private function pick(string $locale, ?string $idValue, ?string $enValue): string
    {
        $primary = $locale === 'en' ? $enValue : $idValue;
        $fallback = $locale === 'en' ? $idValue : $enValue;

        if (is_string($primary) && trim($primary) !== '') {
            return $primary;
        }

        return is_string($fallback) ? $fallback : '';
    }

    /**
     * Format a Carbon date cleanly for Indonesian or English display.
     */
    private function formatLocalizedDate(?Carbon $date, string $locale): string
    {
        if (! $date instanceof Carbon) {
            return '';
        }

        return $locale === 'en'
            ? $date->copy()->locale('en')->translatedFormat('M d, Y')
            : $date->copy()->locale('id')->translatedFormat('d M Y');
    }

    /**
     * Insert thousands separators into an integer digit string without casting to float.
     */
    private function insertThousandsSeparator(string $digits, string $separator): string
    {
        $clean = ltrim(preg_replace('/\D+/', '', $digits) ?? '', '0');

        if ($clean === '') {
            return '0';
        }

        $reversed = strrev($clean);
        $chunks = str_split($reversed, 3);

        return strrev(implode($separator, $chunks));
    }
}

