<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;
use Modules\Platform\Http\Middleware\SetLandingLocale;
use Modules\Platform\Services\LandingPageDataService;

/**
 * Thin controller rendering public Kledo-style marketing pages and handling bilingual locale switches.
 */
class LandingPageController
{
    /**
     * Inject LandingPageDataService to prepare zero-PHP Blade payloads.
     */
    public function __construct(
        private readonly LandingPageDataService $dataService,
    ) {}

    /**
     * Render the main Kledo-style SaaS landing page at GET /.
     */
    public function home(): View
    {
        $locale = App::getLocale();
        $layout = $this->dataService->getSharedLayoutData($locale);
        $page = $this->dataService->getLandingPageData($locale);

        return view('platform::public.home', [
            'layout' => $layout,
            'page' => $page,
        ]);
    }

    /**
     * Render the comprehensive Stage 1-5 features overview page at GET /fitur.
     */
    public function features(): View
    {
        $locale = App::getLocale();
        $title = __('landing.features.title');
        $description = __('landing.features.subtitle');

        return view('platform::public.features', [
            'layout' => $this->dataService->getSharedLayoutData($locale, $title, $description),
            'page' => $this->dataService->getFeaturesPageData($locale),
        ]);
    }

    /**
     * Render the industry solutions index page at GET /solusi.
     */
    public function solutions(): View
    {
        $locale = App::getLocale();
        $title = __('landing.solutions.title');
        $description = __('landing.solutions.subtitle');

        return view('platform::public.solutions', [
            'layout' => $this->dataService->getSharedLayoutData($locale, $title, $description),
            'page' => $this->dataService->getSolutionsIndexData($locale),
        ]);
    }

    /**
     * Render a single industry solution page at GET /solusi/{slug}.
     */
    public function solutionDetail(string $slug): View
    {
        $locale = App::getLocale();
        $page = $this->dataService->getSolutionDetailData($locale, $slug);

        if ($page === null) {
            abort(404);
        }

        return view('platform::public.solution-detail', [
            'layout' => $this->dataService->getSharedLayoutData(
                $locale,
                $page['solution']['title'],
                $page['solution']['subtitle'],
            ),
            'page' => $page,
        ]);
    }

    /**
     * Render the dynamic SaaS pricing, add-ons, matrix, and pricing FAQ page at GET /harga.
     */
    public function pricing(): View
    {
        $locale = App::getLocale();
        $title = __('landing.pricing.title');
        $description = __('landing.pricing.subtitle');

        return view('platform::public.pricing', [
            'layout' => $this->dataService->getSharedLayoutData($locale, $title, $description),
            'page' => $this->dataService->getPricingPageData($locale),
        ]);
    }

    /**
     * Render the About & Zero Fund Holding BYOG security page at GET /tentang.
     */
    public function about(): View
    {
        $locale = App::getLocale();
        $title = __('landing.about.title');
        $description = __('landing.about.subtitle');

        return view('platform::public.about', [
            'layout' => $this->dataService->getSharedLayoutData($locale, $title, $description),
            'page' => $this->dataService->getAboutPageData($locale),
        ]);
    }

    /**
     * Persist the selected public locale (id or en) in session and cookie, then redirect safely back.
     */
    public function switchLocale(Request $request, string $locale): RedirectResponse
    {
        if (! in_array($locale, SetLandingLocale::SUPPORTED_LOCALES, true)) {
            abort(404);
        }

        $request->session()->put(SetLandingLocale::STORAGE_KEY, $locale);
        Cookie::queue(Cookie::make(SetLandingLocale::STORAGE_KEY, $locale, 60 * 24 * 365));

        $previous = url()->previous();
        $fallback = route('platform.landing');
        $target = is_string($previous) && str_starts_with($previous, url('/'))
            ? $previous
            : $fallback;

        return redirect()->to($target);
    }
}

