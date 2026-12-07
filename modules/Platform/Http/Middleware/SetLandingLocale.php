<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves and applies the active public website locale (id or en) from session or cookie.
 */
class SetLandingLocale
{
    /**
     * Supported public website locales.
     *
     * @var list<string>
     */
    public const SUPPORTED_LOCALES = ['id', 'en'];

    /**
     * Session and cookie key used to persist visitor language preference.
     */
    public const STORAGE_KEY = 'landing_locale';

    /**
     * Apply the resolved locale to the current Laravel request lifecycle.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $sessionLocale = $request->session()->get(self::STORAGE_KEY);
        $cookieLocale = $request->cookie(self::STORAGE_KEY);

        $candidate = is_string($sessionLocale) && in_array($sessionLocale, self::SUPPORTED_LOCALES, true)
            ? $sessionLocale
            : (is_string($cookieLocale) && in_array($cookieLocale, self::SUPPORTED_LOCALES, true)
                ? $cookieLocale
                : 'id');

        App::setLocale($candidate);

        return $next($request);
    }
}

