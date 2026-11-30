<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use Illuminate\Contracts\View\View;
use Modules\Platform\Services\SaasLandingCatalogService;

/**
 * Thin controller rendering the public SaaS landing page with dynamic catalog pricing.
 */
class SaasLandingController
{
    /**
     * Inject SaasLandingCatalogService to prepare pre-formatted database pricing data.
     */
    public function __construct(
        private readonly SaasLandingCatalogService $landingCatalogService,
    ) {}

    /**
     * Render the public SaaS landing page at GET /.
     */
    public function __invoke(): View
    {
        $catalog = $this->landingCatalogService->getLandingData();

        return view('platform::landing', [
            'domains' => $catalog['domains'],
            'bundles' => $catalog['bundles'],
            'modules' => $catalog['modules'],
        ]);
    }
}

