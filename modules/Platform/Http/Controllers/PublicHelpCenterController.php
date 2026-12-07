<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Modules\Platform\Models\HelpArticle;
use Modules\Platform\Models\HelpCategory;
use Modules\Platform\Services\LandingPageDataService;

/**
 * Thin controller rendering the bilingual Help Center index, category, article, and helpfulness feedback endpoints.
 */
class PublicHelpCenterController
{
    /**
     * Inject LandingPageDataService for pre-formatted Help Center datasets.
     */
    public function __construct(
        private readonly LandingPageDataService $dataService,
    ) {}

    /**
     * Render the Help Center home page with search (?q=...), categories, and popular guides at GET /bantuan.
     */
    public function index(Request $request): View
    {
        $locale = App::getLocale();
        $search = is_string($request->query('q')) ? $request->query('q') : null;

        return view('platform::public.help.index', [
            'layout' => $this->dataService->getSharedLayoutData(
                $locale,
                __('landing.help.title'),
                __('landing.help.subtitle'),
            ),
            'page' => $this->dataService->getHelpCenterIndexData($locale, $search),
        ]);
    }

    /**
     * Render all published guides inside a specific Help Center category at GET /bantuan/{categorySlug}.
     */
    public function category(string $categorySlug): View
    {
        $locale = App::getLocale();
        $page = $this->dataService->getHelpCategoryData($locale, $categorySlug);

        if ($page === null) {
            abort(404);
        }

        return view('platform::public.help.category', [
            'layout' => $this->dataService->getSharedLayoutData(
                $locale,
                $page['category']['name'],
                $page['category']['description'],
            ),
            'page' => $page,
        ]);
    }

    /**
     * Render a single published Help Center tutorial article at GET /bantuan/{categorySlug}/{articleSlug}.
     */
    public function show(Request $request, string $categorySlug, string $articleSlug): View
    {
        $locale = App::getLocale();
        $sessionKey = $this->voteSessionKey($categorySlug, $articleSlug);
        $votedChoice = is_string($request->session()->get($sessionKey))
            ? $request->session()->get($sessionKey)
            : null;

        $page = $this->dataService->getHelpArticleData($locale, $categorySlug, $articleSlug, $votedChoice);

        if ($page === null) {
            abort(404);
        }

        return view('platform::public.help.show', [
            'layout' => $this->dataService->getSharedLayoutData(
                $locale,
                $page['seo']['title'],
                $page['seo']['description'],
            ),
            'page' => $page,
        ]);
    }

    /**
     * Record a single session-deduplicated helpfulness vote (yes or no) for a published Help Center article.
     */
    public function feedback(Request $request, string $categorySlug, string $articleSlug): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'helpful' => ['required', 'string', 'in:yes,no'],
        ]);

        $category = HelpCategory::query()
            ->where('slug', $categorySlug)
            ->where('is_active', true)
            ->first();

        if (! $category instanceof HelpCategory) {
            abort(404);
        }

        $article = HelpArticle::query()
            ->where('help_category_id', $category->getKey())
            ->where('slug', $articleSlug)
            ->where('is_published', true)
            ->first();

        if (! $article instanceof HelpArticle) {
            abort(404);
        }

        $choice = (string) $validated['helpful'];
        $sessionKey = $this->voteSessionKey($categorySlug, $articleSlug);
        $alreadyVoted = $request->session()->has($sessionKey);

        if (! $alreadyVoted) {
            if ($choice === 'yes') {
                $article->increment('helpful_yes_count');
            } else {
                $article->increment('helpful_no_count');
            }

            $request->session()->put($sessionKey, $choice);
            $article->refresh();
        }

        if ($request->expectsJson()) {
            return response()->json([
                'recorded' => ! $alreadyVoted,
                'choice' => $request->session()->get($sessionKey),
                'helpful_yes_count' => (int) $article->helpful_yes_count,
                'helpful_no_count' => (int) $article->helpful_no_count,
            ]);
        }

        return redirect()
            ->route('platform.help.show', [
                'categorySlug' => $categorySlug,
                'articleSlug' => $articleSlug,
            ])
            ->with('help_feedback_recorded', true);
    }

    /**
     * Build the deterministic session key preventing duplicate helpfulness votes per visitor session.
     */
    private function voteSessionKey(string $categorySlug, string $articleSlug): string
    {
        return "help_feedback_voted.{$categorySlug}.{$articleSlug}";
    }
}

