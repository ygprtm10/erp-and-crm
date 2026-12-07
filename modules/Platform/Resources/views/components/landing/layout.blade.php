<!DOCTYPE html>
<!-- Master layout for the public Kledo-style website, SEO blog, and Help Center aligned with Filament 5 design tokens -->
<html lang="{{ $layout['locale'] }}" class="scroll-smooth">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1" />
        <meta name="csrf-token" content="{{ csrf_token() }}" />
        <title>{{ $layout['seo']['title'] }}</title>
        <meta name="description" content="{{ $layout['seo']['description'] }}" />

        <!-- Backoffice-managed browser tab favicon when configured -->
        @if (! empty($layout['brand']['favicon_url']))
            <link rel="icon" href="{{ $layout['brand']['favicon_url'] }}" />
        @endif

        <!-- Open Graph metadata for social sharing -->
        <meta property="og:type" content="website" />
        <meta property="og:title" content="{{ $layout['seo']['title'] }}" />
        <meta property="og:description" content="{{ $layout['seo']['description'] }}" />
        <meta property="og:url" content="{{ url()->current() }}" />
        @if (! empty($layout['seo']['og_image']))
            <meta property="og:image" content="{{ $layout['seo']['og_image'] }}" />
        @endif

        <!-- Anti-FOUC two-way Dark Mode initializer synced with Filament localStorage keys ('theme' and 'filament:theme:mode') -->
        <script>
            (function () {
                var SHARED_KEY = 'theme';
                var FILAMENT_KEY = 'filament:theme:mode';
                var LEGACY_KEY = 'landing-theme';

                var normalizeMode = function (value) {
                    return value === 'dark' || value === 'light' || value === 'system' ? value : null;
                };

                var applyLandingTheme = function (mode) {
                    var valid = normalizeMode(mode) || 'system';
                    var prefersDark = Boolean(window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
                    var isDark = valid === 'dark' || (valid === 'system' && prefersDark);
                    document.documentElement.classList.toggle('dark', isDark);
                    window.dispatchEvent(new CustomEvent('platform-theme-synced', { detail: { mode: valid, isDark: isDark } }));
                };

                try {
                    var legacy = normalizeMode(localStorage.getItem(LEGACY_KEY));
                    var shared = normalizeMode(localStorage.getItem(SHARED_KEY));
                    var filamentMode = normalizeMode(localStorage.getItem(FILAMENT_KEY));

                    if (legacy) {
                        localStorage.removeItem(LEGACY_KEY);
                        if (!shared && !filamentMode) {
                            shared = legacy;
                        }
                    }

                    var resolved = shared || filamentMode || 'system';

                    if (shared || filamentMode) {
                        localStorage.setItem(SHARED_KEY, resolved);
                        localStorage.setItem(FILAMENT_KEY, resolved);
                    }

                    applyLandingTheme(resolved);
                } catch (e) {
                    applyLandingTheme('system');
                }

                window.addEventListener('storage', function (event) {
                    if (!event || (event.key !== SHARED_KEY && event.key !== FILAMENT_KEY)) {
                        return;
                    }

                    var nextMode = normalizeMode(event.newValue);
                    if (!nextMode) {
                        return;
                    }

                    try {
                        if (event.key === SHARED_KEY && localStorage.getItem(FILAMENT_KEY) !== nextMode) {
                            localStorage.setItem(FILAMENT_KEY, nextMode);
                        } else if (event.key === FILAMENT_KEY && localStorage.getItem(SHARED_KEY) !== nextMode) {
                            localStorage.setItem(SHARED_KEY, nextMode);
                        }
                    } catch (e) {}

                    applyLandingTheme(nextMode);
                });
            })();
        </script>

        <!-- Inter webfont matching Filament 5 default typography -->
        <link rel="preconnect" href="https://fonts.bunny.net" crossorigin />
        <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700,800&display=swap" rel="stylesheet" />

        @vite(['resources/css/app.css', 'resources/js/app.js'])

        <!-- Dynamic Backoffice-managed primary theme CSS custom properties (strictly sanitized OKLCH/hex tokens) -->
        @if (! empty($layout['themeCssVariables']))
            <style id="platform-theme-variables">{!! $layout['themeCssVariables'] !!}</style>
        @endif
    </head>
    <body class="min-h-screen bg-zinc-50 font-sans text-zinc-950 antialiased transition-colors duration-200 dark:bg-[#09090B] dark:text-zinc-100">
        <!-- Full-width slim top announcement bar for active public promo codes (scrolls naturally above sticky navbar) -->
        <x-landing.promo-announcement-bar
            :promos="$layout['announcementPromos'] ?? []"
            :show-pricing-cta="! ($layout['isPricingPage'] ?? false)"
        />

        <!-- Responsive Kledo-style top navigation bar -->
        <x-landing.navbar :layout="$layout" />

        <!-- Page main content slot -->
        <main>
            {{ $slot }}
        </main>

        <!-- Clean 4-column public footer without any backoffice links -->
        <x-landing.footer :layout="$layout" />

        <!-- Local Livewire/Alpine runtime powering interactive tabs, dropdowns, accordions, and dark mode toggle -->
        @livewireScripts
    </body>
</html>

