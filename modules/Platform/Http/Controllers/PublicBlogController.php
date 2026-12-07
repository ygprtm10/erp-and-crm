<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Modules\Platform\Services\LandingPageDataService;

/**
 * Thin controller rendering the public bilingual SEO Blog listing and article detail pages.
 */
class PublicBlogController
{
    /**
     * Inject LandingPageDataService for pre-formatted blog datasets.
     */
    public function __construct(
        private readonly LandingPageDataService $dataService,
    ) {}

    /**
     * Render the blog index page with search (?q=...) and category (?kategori=...) filtering at GET /blog.
     */
    public function index(Request $request): View
    {
        $locale = App::getLocale();
        $categorySlug = is_string($request->query('kategori')) ? $request->query('kategori') : null;
        $search = is_string($request->query('q')) ? $request->query('q') : null;

        return view('platform::public.blog.index', [
            'layout' => $this->dataService->getSharedLayoutData(
                $locale,
                __('landing.blog.title'),
                __('landing.blog.subtitle'),
            ),
            'page' => $this->dataService->getBlogIndexData($locale, $categorySlug, $search),
        ]);
    }

    /**
     * Render a single publicly visible SEO blog article at GET /blog/{slug}; returns 404 for draft/future posts.
     */
    public function show(string $slug): View
    {
        $locale = App::getLocale();
        $page = $this->dataService->getBlogDetailData($locale, $slug);

        if ($page === null) {
            abort(404);
        }

        return view('platform::public.blog.show', [
            'layout' => $this->dataService->getSharedLayoutData(
                $locale,
                $page['seo']['title'],
                $page['seo']['description'],
                $page['seo']['og_image'],
            ),
            'page' => $page,
        ]);
    }
}

