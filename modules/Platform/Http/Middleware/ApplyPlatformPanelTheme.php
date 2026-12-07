<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Filament\Support\Colors\ColorManager;
use Filament\Support\Facades\FilamentColor;
use Illuminate\Http\Request;
use Modules\Platform\Services\PlatformBrandingService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dynamically applies the Backoffice-managed brand name and scoped primary color palette to Filament panels on every HTTP request.
 */
class ApplyPlatformPanelTheme
{
    /**
     * Inject the cached PlatformBrandingService.
     */
    public function __construct(
        private readonly PlatformBrandingService $brandingService,
    ) {}

    /**
     * Register the scoped Filament primary palette and override the current panel's brand name from database settings.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $scope = PlatformBrandingService::SCOPE_APP): Response
    {
        $resolvedScope = strtolower(trim($scope)) === PlatformBrandingService::SCOPE_BACKOFFICE
            ? PlatformBrandingService::SCOPE_BACKOFFICE
            : PlatformBrandingService::SCOPE_APP;

        /** Reset any cached ColorManager instance so primary palette changes apply immediately across single-process/multi-panel requests. */
        app()->forgetInstance(ColorManager::class);
        FilamentColor::clearResolvedInstance(ColorManager::class);

        /** Force the live panel brand name, logos, and favicon from database settings so every panel stays synchronized. */
        $panel = Filament::getCurrentPanel();

        if ($panel !== null) {
            $panel->brandName(
                $this->brandingService->getPanelBrandName($resolvedScope),
            );

            $panel->favicon($this->brandingService->getFaviconUrl());

            $logoLightUrl = $this->brandingService->getLogoLightUrl();

            if ($logoLightUrl !== null) {
                $panel
                    ->brandLogo($logoLightUrl)
                    ->darkModeBrandLogo($this->brandingService->getLogoDarkUrl())
                    ->brandLogoHeight('2rem');
            } else {
                $panel
                    ->brandLogo(null)
                    ->darkModeBrandLogo(null);
            }
        }

        /** Override the panel primary palette dynamically via ColorManager using OKLCH shades generated from the saved hex token. */
        app(ColorManager::class)->register([
            'primary' => $this->brandingService->getFilamentPrimaryPalette($resolvedScope),
        ]);

        return $next($request);
    }
}
