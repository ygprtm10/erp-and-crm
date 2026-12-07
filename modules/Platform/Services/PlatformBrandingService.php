<?php

declare(strict_types=1);

namespace Modules\Platform\Services;

use Filament\Support\Colors\Color;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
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
     * @return array{brand_name: string, app_primary_color: string, backoffice_primary_color: string}
     */
    private function resolveBrandingPayload(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (
            is_array($cached)
            && isset($cached['brand_name'], $cached['app_primary_color'], $cached['backoffice_primary_color'])
            && is_string($cached['brand_name'])
            && is_string($cached['app_primary_color'])
            && is_string($cached['backoffice_primary_color'])
        ) {
            return [
                'brand_name' => $this->normalizeBrandName($cached['brand_name']),
                'app_primary_color' => $this->normalizeHexColor($cached['app_primary_color'], self::DEFAULT_APP_PRIMARY_COLOR),
                'backoffice_primary_color' => $this->normalizeHexColor($cached['backoffice_primary_color'], self::DEFAULT_BACKOFFICE_PRIMARY_COLOR),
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
        ];

        Cache::put(self::CACHE_KEY, $payload, self::CACHE_TTL_SECONDS);

        return $payload;
    }

    /**
     * Build the default branding payload when no database row is available yet.
     *
     * @return array{brand_name: string, app_primary_color: string, backoffice_primary_color: string}
     */
    private function defaultPayload(): array
    {
        return [
            'brand_name' => self::DEFAULT_BRAND_NAME,
            'app_primary_color' => self::DEFAULT_APP_PRIMARY_COLOR,
            'backoffice_primary_color' => self::DEFAULT_BACKOFFICE_PRIMARY_COLOR,
        ];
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
