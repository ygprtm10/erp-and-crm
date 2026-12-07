<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use Filament\Support\Colors\Color;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\Platform\Models\LandingSiteSetting;
use PDOException;

/**
 * Single Source of Truth for cached platform branding (brand name) and dual theme primary colors across public website, App, POS, Pay, and Backoffice panels.
 */
class PlatformBrandingService
{
    /**
     * Cache key storing the plain-array branding payload safely under serializable_classes=false.
     */
    public const CACHE_KEY = 'platform.branding.v1';

    /**
     * Cache TTL in seconds (automatically flushed whenever LandingSiteSetting is saved or deleted).
     */
    private const CACHE_TTL_SECONDS = 3600;

    /**
     * Scope identifier for Public Landing, Tenant App (/app), POS (/pos), and Pay (/pay).
     */
    public const SCOPE_APP = 'app';

    /**
     * Scope identifier for Super Admin Backoffice (/backoffice).
     */
    public const SCOPE_BACKOFFICE = 'backoffice';

    /**
     * Fallback brand name when landing_site_settings is unavailable or empty.
     */
    public const DEFAULT_BRAND_NAME = 'NusaERP';

    /**
     * Default hex primary color for Public Landing, Tenant App (/app), POS (/pos), and Pay (/pay).
     */
    public const DEFAULT_APP_PRIMARY_COLOR = '#2563EB';

    /**
     * Default hex primary color for Super Admin Backoffice (/backoffice).
     */
    public const DEFAULT_BACKOFFICE_PRIMARY_COLOR = '#D97706';

    /**
     * Curated quick-select primary color presets for the Backoffice Tema & Warna settings tab.
     *
     * @var array<string, string>
     */
    public const COLOR_PRESETS = [
        '#2563EB' => 'Biru Profesional (#2563EB)',
        '#059669' => 'Emerald (#059669)',
        '#0D9488' => 'Teal (#0D9488)',
        '#4F46E5' => 'Indigo (#4F46E5)',
        '#D97706' => 'Amber (#D97706)',
        '#E11D48' => 'Rose (#E11D48)',
    ];

    /**
     * Strictly allowed raster MIME types for DomPDF Base64 Data URI embedding.
     *
     * @var list<string>
     */
    private const ALLOWED_PDF_MIMES = [
        'image/png',
        'image/jpeg',
    ];

    /**
     * Storage directory prefix for platform branding assets managed via Backoffice.
     */
    private const BRANDING_STORAGE_PREFIX = 'platform-branding/';

    /**
     * Return the active platform brand name configured in Backoffice (defaults to NusaERP).
     */
    public function getBrandName(): string
    {
        return $this->resolveBrandingPayload()['brand_name'];
    }

    /**
     * Return the panel-scoped brand name (appends "Backoffice" for the Super Admin panel).
     */
    public function getPanelBrandName(string $scope = self::SCOPE_APP): string
    {
        $brandName = $this->getBrandName();

        return $this->normalizeScope($scope) === self::SCOPE_BACKOFFICE
            ? "{$brandName} Backoffice"
            : $brandName;
    }

    /**
     * Return the public URL of the primary (Light Mode) platform logo when the file exists on disk 'public'.
     */
    public function getLogoLightUrl(): ?string
    {
        $path = $this->resolveBrandingPayload()['logo_light_path'];

        return $this->resolveExistingPublicUrl($path);
    }

    /**
     * Return the public URL of the Dark Mode platform logo, gracefully falling back to the primary Light Mode logo.
     */
    public function getLogoDarkUrl(): ?string
    {
        $darkPath = $this->resolveBrandingPayload()['logo_dark_path'];
        $darkUrl = $this->resolveExistingPublicUrl($darkPath);

        if ($darkUrl !== null) {
            return $darkUrl;
        }

        return $this->getLogoLightUrl();
    }

    /**
     * Return the public URL of the configured browser tab favicon when the file exists on disk 'public'.
     */
    public function getFaviconUrl(): ?string
    {
        $path = $this->resolveBrandingPayload()['favicon_path'];

        return $this->resolveExistingPublicUrl($path);
    }

    /**
     * Return a DomPDF-safe Base64 Data URI for the primary platform logo read locally from public storage.
     */
    public function getPdfLogoDataUri(): ?string
    {
        $path = $this->resolveBrandingPayload()['logo_light_path'];

        if ($path === null || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        $binary = Storage::disk('public')->get($path);

        if (! is_string($binary) || $binary === '') {
            return null;
        }

        $info = @getimagesizefromstring($binary);
        $mime = is_array($info) && isset($info['mime']) ? strtolower((string) $info['mime']) : null;

        if ($mime === null || ! in_array($mime, self::ALLOWED_PDF_MIMES, true)) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode($binary);
    }

    /**
     * Safely delete replaced or cleared platform branding image files from disk 'public'.
     *
     * @param  array<string, string|null>  $previousPaths
     * @param  array<string, string|null>  $nextPaths
     */
    public function deleteReplacedBrandingFiles(array $previousPaths, array $nextPaths): void
    {
        foreach ($previousPaths as $key => $previousRaw) {
            $previous = $this->normalizeStoragePath($previousRaw);
            $next = $this->normalizeStoragePath($nextPaths[$key] ?? null);

            if ($previous === null || $previous === $next) {
                continue;
            }

            if (str_starts_with($previous, self::BRANDING_STORAGE_PREFIX) && Storage::disk('public')->exists($previous)) {
                Storage::disk('public')->delete($previous);
            }
        }
    }

    /**
     * Return the validated uppercase hex primary color for Public Landing, /app, /pos, and /pay.
     */
    public function getAppPrimaryColor(): string
    {
        return $this->resolveBrandingPayload()['app_primary_color'];
    }

    /**
     * Return the validated uppercase hex primary color dedicated to /backoffice.
     */
    public function getBackofficePrimaryColor(): string
    {
        return $this->resolveBrandingPayload()['backoffice_primary_color'];
    }

    /**
     * Resolve the validated hex primary color matching the requested panel scope.
     */
    public function getPrimaryColorForScope(string $scope = self::SCOPE_APP): string
    {
        return $this->normalizeScope($scope) === self::SCOPE_BACKOFFICE
            ? $this->getBackofficePrimaryColor()
            : $this->getAppPrimaryColor();
    }

    /**
     * Generate a Filament 5 OKLCH shade palette (50-950) from the configured hex primary color for the given scope.
     *
     * @return array<int, string>
     */
    public function getFilamentPrimaryPalette(string $scope = self::SCOPE_APP): array
    {
        return Color::hex($this->getPrimaryColorForScope($scope));
    }

    /**
     * Generate strictly sanitized :root CSS custom property overrides synchronizing Tailwind v4 primary/blue accent tokens on all public website pages.
     */
    public function getLandingCssVariables(): string
    {
        $hex = $this->getAppPrimaryColor();
        $palette = Color::hex($hex);
        $declarations = [
            "--platform-primary-hex: {$hex};",
        ];

        foreach ($palette as $shade => $oklchValue) {
            $safeShade = (int) $shade;
            $safeValue = $this->sanitizeCssColorValue((string) $oklchValue);

            if ($safeValue === '') {
                continue;
            }

            /** Override Filament --primary-*, Tailwind --color-primary-*, and public landing --color-blue-* tokens atomically. */
            $declarations[] = "--primary-{$safeShade}: {$safeValue};";
            $declarations[] = "--color-primary-{$safeShade}: {$safeValue};";
            $declarations[] = "--color-blue-{$safeShade}: {$safeValue};";
        }

        return ':root { '.implode(' ', $declarations).' }';
    }

    /**
     * Validate and normalize a 6-digit hex color string (#RRGGBB) or return the provided safe fallback.
     */
    public function normalizeHexColor(?string $value, string $fallback): string
    {
        $candidate = is_string($value) ? strtoupper(trim($value)) : '';

        if (preg_match('/^#[0-9A-F]{6}$/', $candidate) === 1) {
            return $candidate;
        }

        return strtoupper($fallback);
    }

    /**
     * Clear the cached platform branding payload immediately.
     */
    public function flushCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Load the cached plain-array branding payload safely while remaining resilient during initial CLI migrations.
     *
     * @return array{
     *     brand_name: string,
     *     app_primary_color: string,
     *     backoffice_primary_color: string,
     *     logo_light_path: string|null,
     *     logo_dark_path: string|null,
     *     favicon_path: string|null
     * }
     */
    private function resolveBrandingPayload(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (
            is_array($cached)
            && isset($cached['brand_name'], $cached['app_primary_color'], $cached['backoffice_primary_color'])
            && array_key_exists('logo_light_path', $cached)
            && array_key_exists('logo_dark_path', $cached)
            && array_key_exists('favicon_path', $cached)
            && is_string($cached['brand_name'])
            && is_string($cached['app_primary_color'])
            && is_string($cached['backoffice_primary_color'])
        ) {
            return [
                'brand_name' => $this->normalizeBrandName($cached['brand_name']),
                'app_primary_color' => $this->normalizeHexColor($cached['app_primary_color'], self::DEFAULT_APP_PRIMARY_COLOR),
                'backoffice_primary_color' => $this->normalizeHexColor($cached['backoffice_primary_color'], self::DEFAULT_BACKOFFICE_PRIMARY_COLOR),
                'logo_light_path' => $this->normalizeStoragePath(is_string($cached['logo_light_path']) ? $cached['logo_light_path'] : null),
                'logo_dark_path' => $this->normalizeStoragePath(is_string($cached['logo_dark_path']) ? $cached['logo_dark_path'] : null),
                'favicon_path' => $this->normalizeStoragePath(is_string($cached['favicon_path']) ? $cached['favicon_path'] : null),
            ];
        }

        if ($cached !== null) {
            Cache::forget(self::CACHE_KEY);
        }

        try {
            if (! Schema::hasTable('landing_site_settings')) {
                return $this->defaultPayload();
            }

            $record = LandingSiteSetting::query()->first();
        } catch (QueryException|PDOException) {
            /** Safely fall back to defaults only when database/table is not yet bootstrapped (e.g., fresh CLI migrations). */
            return $this->defaultPayload();
        }

        if (! $record instanceof LandingSiteSetting) {
            return $this->defaultPayload();
        }

        $raw = $record->getAttributes();
        $payload = [
            'brand_name' => $this->normalizeBrandName(isset($raw['brand_name']) ? (string) $raw['brand_name'] : null),
            'app_primary_color' => $this->normalizeHexColor(
                isset($raw['app_primary_color']) ? (string) $raw['app_primary_color'] : null,
                self::DEFAULT_APP_PRIMARY_COLOR,
            ),
            'backoffice_primary_color' => $this->normalizeHexColor(
                isset($raw['backoffice_primary_color']) ? (string) $raw['backoffice_primary_color'] : null,
                self::DEFAULT_BACKOFFICE_PRIMARY_COLOR,
            ),
            'logo_light_path' => $this->normalizeStoragePath(isset($raw['logo_light_path']) ? (string) $raw['logo_light_path'] : null),
            'logo_dark_path' => $this->normalizeStoragePath(isset($raw['logo_dark_path']) ? (string) $raw['logo_dark_path'] : null),
            'favicon_path' => $this->normalizeStoragePath(isset($raw['favicon_path']) ? (string) $raw['favicon_path'] : null),
        ];

        Cache::put(self::CACHE_KEY, $payload, self::CACHE_TTL_SECONDS);

        return $payload;
    }

    /**
     * Build the default branding payload when no database row is available yet.
     *
     * @return array{
     *     brand_name: string,
     *     app_primary_color: string,
     *     backoffice_primary_color: string,
     *     logo_light_path: string|null,
     *     logo_dark_path: string|null,
     *     favicon_path: string|null
     * }
     */
    private function defaultPayload(): array
    {
        return [
            'brand_name' => self::DEFAULT_BRAND_NAME,
            'app_primary_color' => self::DEFAULT_APP_PRIMARY_COLOR,
            'backoffice_primary_color' => self::DEFAULT_BACKOFFICE_PRIMARY_COLOR,
            'logo_light_path' => null,
            'logo_dark_path' => null,
            'favicon_path' => null,
        ];
    }

    /**
     * Resolve a public storage URL only if the normalized relative file path exists on disk 'public'.
     */
    private function resolveExistingPublicUrl(?string $path): ?string
    {
        $clean = $this->normalizeStoragePath($path);

        if ($clean === null || ! Storage::disk('public')->exists($clean)) {
            return null;
        }

        return Storage::disk('public')->url($clean);
    }

    /**
     * Normalize and validate a relative storage path, rejecting directory traversal segments.
     */
    private function normalizeStoragePath(?string $path): ?string
    {
        if (! is_string($path)) {
            return null;
        }

        $trimmed = ltrim(trim($path), '/');

        if ($trimmed === '' || str_contains($trimmed, '..')) {
            return null;
        }

        return $trimmed;
    }

    /**
     * Normalize panel scope string to either 'app' or 'backoffice'.
     */
    private function normalizeScope(string $scope): string
    {
        return strtolower(trim($scope)) === self::SCOPE_BACKOFFICE
            ? self::SCOPE_BACKOFFICE
            : self::SCOPE_APP;
    }

    /**
     * Trim and sanitize the brand name with safe fallback when empty.
     */
    private function normalizeBrandName(?string $value): string
    {
        $clean = is_string($value) ? trim(strip_tags($value)) : '';

        return $clean !== '' ? $clean : self::DEFAULT_BRAND_NAME;
    }

    /**
     * Ensure generated CSS color values contain strictly safe characters (no injection payloads).
     */
    private function sanitizeCssColorValue(string $value): string
    {
        $trimmed = trim($value);

        if (preg_match('/^oklch\(\s*[0-9.]+%?\s+[0-9.]+\s+[0-9.]+\s*\)$/', $trimmed) === 1) {
            return $trimmed;
        }

        if (preg_match('/^#[0-9A-Fa-f]{6}$/', $trimmed) === 1) {
            return strtoupper($trimmed);
        }

        return '';
    }
}
