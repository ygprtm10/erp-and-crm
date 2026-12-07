<!DOCTYPE html>
<!-- Master layout for the public Kledo-style website, SEO blog, and Help Center aligned with Filament 5 design tokens -->
<html lang="{{ $layout['locale'] }}" class="scroll-smooth">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1" />
        <meta name="csrf-token" content="{{ csrf_token() }}" />
        <title>{{ $layout['seo']['title'] }}</title>
        <meta name="description" content="{{ $layout['seo']['description'] }}" />

        <!-- Open Graph metadata for social sharing -->
        <meta property="og:type" content="website" />
        <meta property="og:title" content="{{ $layout['seo']['title'] }}" />
        <meta property="og:description" content="{{ $layout['seo']['description'] }}" />
        <meta property="og:url" content="{{ url()->current() }}" />
        @if (! empty($layout['seo']['og_image']))
            <meta property="og:image" content="{{ $layout['seo']['og_image'] }}" />
        @endif

        <!-- Anti-FOUC dark mode initializer executed before first paint -->
        <script>
            (function () {
                try {
                    var stored = localStorage.getItem('landing-theme');
                    var prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
                    if (stored === 'dark' || (!stored && prefersDark)) {
                        document.documentElement.classList.add('dark');
                    } else {
                        document.documentElement.classList.remove('dark');
                    }
                } catch (e) {}
            })();
        </script>

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="min-h-screen bg-gray-50 font-sans text-gray-900 antialiased transition-colors duration-200 dark:bg-gray-950 dark:text-gray-100">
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

